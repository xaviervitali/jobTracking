<?php

namespace App\Service;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\OverloadedException;
use Anthropic\Core\Exceptions\PaymentRequiredException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use Anthropic\Core\Exceptions\APIStatusException;
use App\Entity\User;
use Smalot\PdfParser\Parser;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Rédige les lettres de motivation avec Claude (API Anthropic).
 *
 * Pour maîtriser les crédits :
 *  - une lettre déjà générée pour la même offre et le même CV est resservie depuis le cache ;
 *  - un quota quotidien par utilisateur et un plafond quotidien pour toute l'application
 *    (variables CLAUDE_DAILY_LIMIT_PER_USER et CLAUDE_DAILY_LIMIT_TOTAL) ;
 *  - l'offre et le CV envoyés sont limités en taille.
 */
class CoverLetterWriter
{
    private const MODEL = 'claude-opus-5-5';
    private const MAX_INPUT_CHARS = 8000; // par texte (offre, CV) : une offre ou un CV dépasse rarement cette taille

    public function __construct(
        private CacheInterface $cache,
        private string $apiKey,
        private int $dailyLimitPerUser,
        private int $dailyLimitTotal,
    ) {
    }

    /** @throws CoverLetterException avec un message à afficher tel quel */
    public function write(User $user, string $title, string $company, string $description, string $cvText): string
    {
        if ($this->apiKey === '') {
            throw new CoverLetterException('Génération de lettre non configurée (ANTHROPIC_API_KEY absente sur le serveur).');
        }

        $description = mb_substr(trim($description), 0, self::MAX_INPUT_CHARS);
        $cvText = mb_substr(trim($cvText), 0, self::MAX_INPUT_CHARS);
        $signature = trim(($user->getFirstname() ?? '') . ' ' . ($user->getLastname() ?? ''));

        // Même offre, même CV : on ne repaie pas la même lettre (conservée 30 jours).
        $cacheKey = 'letter_' . $user->getId() . '_' . hash('sha256', json_encode([$title, $company, $description, $cvText, $signature]));

        return $this->cache->get($cacheKey, function (ItemInterface $item) use ($user, $title, $company, $description, $cvText, $signature) {
            $item->expiresAfter(30 * 86400);
            $this->checkQuota($user);
            $letter = $this->generate($title, $company, $description, $cvText, $signature);
            // Seules les lettres réellement produites sont décomptées.
            $this->increment('user_' . $user->getId());
            $this->increment('total');

            return $letter;
        });
    }

    /** Lettres encore disponibles aujourd'hui pour cet utilisateur. */
    public function remainingToday(User $user): int
    {
        $used = $this->counter('user_' . $user->getId());
        $usedTotal = $this->counter('total');

        return max(0, min($this->dailyLimitPerUser - $used, $this->dailyLimitTotal - $usedTotal));
    }

    public function extractCvText(string $pdfPath): string
    {
        return (new Parser())->parseFile($pdfPath)->getText();
    }

    private function checkQuota(User $user): void
    {
        if ($this->counter('user_' . $user->getId()) >= $this->dailyLimitPerUser) {
            throw new CoverLetterException(sprintf('Limite de %d lettres par jour atteinte. Réessaie demain.', $this->dailyLimitPerUser));
        }
        if ($this->counter('total') >= $this->dailyLimitTotal) {
            throw new CoverLetterException('Limite quotidienne de génération atteinte pour l\'application. Réessaie demain.');
        }
    }

    private function counterKey(string $name): string
    {
        return 'claude_quota_' . date('Ymd') . '_' . $name;
    }

    private function counter(string $name): int
    {
        return (int) $this->cache->get($this->counterKey($name), function (ItemInterface $item) {
            $item->expiresAfter(2 * 86400);

            return 0;
        });
    }

    private function increment(string $name): void
    {
        $value = $this->counter($name) + 1;
        $this->cache->delete($this->counterKey($name));
        $this->cache->get($this->counterKey($name), function (ItemInterface $item) use ($value) {
            $item->expiresAfter(2 * 86400);

            return $value;
        });
    }

    private function generate(string $title, string $company, string $description, string $cvText, string $signature): string
    {
        $instructions = <<<TXT
Tu rédiges une lettre de motivation en français pour la candidature décrite par l'utilisateur.

- 250 à 350 mots, ton professionnel et direct, sans formules creuses.
- Commence par « Madame, Monsieur, » et termine par une formule de politesse suivie de la signature : {$signature}.
- Relie 2 ou 3 expériences ou compétences réelles du CV aux besoins précis de l'offre.
- N'invente rien qui ne figure pas dans le CV : ni diplôme, ni expérience, ni chiffre.
- Pas d'en-tête (adresses, date, objet), pas de crochets ni de champs à compléter, pas de markdown.
- Réponds uniquement avec le texte de la lettre.
TXT;

        $client = new Client(apiKey: $this->apiKey);

        try {
            $message = $client->beta->messages->create(
                model: self::MODEL,
                maxTokens: 16000,
                system: $instructions,
                messages: [[
                    'role' => 'user',
                    'content' => "<offre>\nPoste : {$title}\nEntreprise : {$company}\n\n{$description}\n</offre>\n\n<cv>\n{$cvText}\n</cv>",
                ]],
                // Rédaction courte et cadrée : peu de réflexion nécessaire, donc moins de jetons facturés.
                outputConfig: ['effort' => 'low'],
                // Si la demande est déclinée par un filtre de sécurité, l'API réessaie sur le modèle de repli prévu.
                betas: ['server-side-fallback-2026-07-01'],
                fallbacks: 'default',
            );
        } catch (AuthenticationException|PermissionDeniedException) {
            throw new CoverLetterException('Clé API Anthropic refusée (ANTHROPIC_API_KEY sur le serveur).');
        } catch (PaymentRequiredException) {
            throw new CoverLetterException('Crédits Anthropic épuisés.');
        } catch (RateLimitException|OverloadedException) {
            throw new CoverLetterException('Service de rédaction très sollicité, réessaie dans une minute.');
        } catch (BadRequestException $e) {
            throw new CoverLetterException('Requête refusée par l\'API Anthropic : ' . $e->getMessage());
        } catch (APIStatusException|APIConnectionException) {
            throw new CoverLetterException('Service de rédaction indisponible pour le moment.');
        }

        if ($message->stopReason === 'refusal') {
            throw new CoverLetterException('La lettre n\'a pas pu être rédigée pour cette offre.');
        }

        $text = '';
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }
        if (trim($text) === '') {
            throw new CoverLetterException('La rédaction n\'a rien renvoyé, réessaie.');
        }

        return trim($text);
    }
}
