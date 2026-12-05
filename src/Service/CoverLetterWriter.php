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
 * Chaque utilisateur peut enregistrer sa propre clé API (facturée sur son compte) ;
 * sinon la clé du serveur est utilisée, avec un petit quota d'essai.
 *
 * Pour maîtriser les crédits :
 *  - une lettre déjà générée pour la même offre et le même CV est resservie depuis le cache ;
 *  - clé du serveur : quota quotidien par utilisateur et plafond pour toute l'application
 *    (CLAUDE_DAILY_LIMIT_PER_USER, CLAUDE_DAILY_LIMIT_TOTAL) ;
 *  - clé personnelle : limite de sécurité par jour (CLAUDE_DAILY_LIMIT_OWN_KEY) ;
 *  - l'offre et le CV envoyés sont limités en taille.
 */
class CoverLetterWriter
{
    private const MODEL = 'claude-opus-5-5';
    private const MAX_INPUT_CHARS = 8000; // par texte (offre, CV) : une offre ou un CV dépasse rarement cette taille

    public function __construct(
        private CacheInterface $cache,
        private ApiKeyCipher $cipher,
        private string $apiKey,
        private int $dailyLimitPerUser,
        private int $dailyLimitTotal,
        private int $dailyLimitOwnKey,
    ) {
    }

    /** @throws CoverLetterException avec un message à afficher tel quel */
    public function write(User $user, string $title, string $company, string $description, string $cvText): string
    {
        $ownKey = $this->userKey($user);
        if ($ownKey === null && $this->apiKey === '') {
            throw new CoverLetterException('Ajoute ta clé API Anthropic dans ton profil pour générer des lettres.');
        }

        $description = mb_substr(trim($description), 0, self::MAX_INPUT_CHARS);
        $cvText = mb_substr(trim($cvText), 0, self::MAX_INPUT_CHARS);
        $signature = trim(($user->getFirstname() ?? '') . ' ' . ($user->getLastname() ?? ''));

        // Même offre, même CV : on ne repaie pas la même lettre (conservée 30 jours).
        $cacheKey = 'letter_' . $user->getId() . '_' . hash('sha256', json_encode([$title, $company, $description, $cvText, $signature]));

        return $this->cache->get($cacheKey, function (ItemInterface $item) use ($user, $ownKey, $title, $company, $description, $cvText, $signature) {
            $item->expiresAfter(30 * 86400);
            $this->checkQuota($user, $ownKey !== null);
            $letter = $this->generate($ownKey ?? $this->apiKey, $ownKey !== null, $title, $company, $description, $cvText, $signature);
            // Seules les lettres réellement produites sont décomptées.
            if ($ownKey !== null) {
                $this->increment('own_' . $user->getId());
            } else {
                $this->increment('user_' . $user->getId());
                $this->increment('total');
            }

            return $letter;
        });
    }

    /** Lettres encore disponibles aujourd'hui pour cet utilisateur. */
    public function remainingToday(User $user): int
    {
        if ($this->userKey($user) !== null) {
            return max(0, $this->dailyLimitOwnKey - $this->counter('own_' . $user->getId()));
        }
        if ($this->apiKey === '') {
            return 0;
        }
        $used = $this->counter('user_' . $user->getId());
        $usedTotal = $this->counter('total');

        return max(0, min($this->dailyLimitPerUser - $used, $this->dailyLimitTotal - $usedTotal));
    }

    /** Clé personnelle déchiffrée de l'utilisateur, ou null s'il n'en a pas. */
    private function userKey(User $user): ?string
    {
        $stored = $user->getAnthropicApiKeyEncrypted();
        if (!$stored || !$this->cipher->isConfigured()) {
            return null;
        }

        return $this->cipher->decrypt($stored);
    }

    /**
     * Vérifie qu'une clé est acceptée par l'API Anthropic (liste des modèles : aucun jeton facturé).
     *
     * @throws CoverLetterException si la clé est refusée ou si la vérification est impossible
     */
    public function validateKey(string $key): void
    {
        try {
            (new Client(apiKey: $key))->models->list(limit: 1);
        } catch (AuthenticationException|PermissionDeniedException) {
            throw new CoverLetterException('Clé refusée par Anthropic : vérifie-la sur platform.claude.com.');
        } catch (APIStatusException|APIConnectionException) {
            throw new CoverLetterException('Impossible de vérifier la clé pour le moment, réessaie plus tard.');
        }
    }

    public function extractCvText(string $pdfPath): string
    {
        return (new Parser())->parseFile($pdfPath)->getText();
    }

    private function checkQuota(User $user, bool $ownKey): void
    {
        if ($ownKey) {
            if ($this->counter('own_' . $user->getId()) >= $this->dailyLimitOwnKey) {
                throw new CoverLetterException(sprintf('Limite de sécurité de %d lettres par jour atteinte. Réessaie demain.', $this->dailyLimitOwnKey));
            }

            return;
        }
        if ($this->counter('user_' . $user->getId()) >= $this->dailyLimitPerUser) {
            throw new CoverLetterException(sprintf('Limite d\'essai de %d lettres par jour atteinte. Ajoute ta clé API Anthropic dans ton profil pour en générer davantage.', $this->dailyLimitPerUser));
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

    private function generate(string $apiKey, bool $ownKey, string $title, string $company, string $description, string $cvText, string $signature): string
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

        $client = new Client(apiKey: $apiKey);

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
            throw new CoverLetterException($ownKey
                ? 'Ta clé API Anthropic est refusée : vérifie-la ou remplace-la dans ton profil.'
                : 'Clé API Anthropic du serveur refusée.');
        } catch (PaymentRequiredException) {
            throw new CoverLetterException($ownKey
                ? 'Crédits épuisés sur ton compte Anthropic.'
                : 'Crédits d\'essai épuisés : ajoute ta clé API Anthropic dans ton profil.');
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
