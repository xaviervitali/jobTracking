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
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Rédige les lettres de motivation avec une IA : Claude (Anthropic), ChatGPT (OpenAI) ou Mistral.
 *
 * Chaque utilisateur peut enregistrer sa propre clé API chez l'un de ces fournisseurs (facturée sur son compte) ;
 * sinon la clé Anthropic du serveur est utilisée, avec un petit quota d'essai.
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

    /** Fournisseurs acceptés pour les clés personnelles. */
    public const PROVIDERS = [
        'anthropic' => ['label' => 'Claude (Anthropic)', 'console' => 'https://platform.claude.com/settings/keys', 'pattern' => '/^sk-ant-[A-Za-z0-9_\-]{20,300}$/', 'example' => 'sk-ant-…'],
        'openai' => ['label' => 'ChatGPT (OpenAI)', 'console' => 'https://platform.openai.com/api-keys', 'pattern' => '/^sk-(?!ant-)[A-Za-z0-9_\-]{20,300}$/', 'example' => 'sk-…'],
        'mistral' => ['label' => 'Mistral', 'console' => 'https://console.mistral.ai/api-keys', 'pattern' => '/^[A-Za-z0-9]{20,100}$/', 'example' => '32 caractères'],
    ];

    /** API compatibles « chat completions » (OpenAI, Mistral). */
    private const CHAT_APIS = [
        'openai' => 'https://api.openai.com/v1',
        'mistral' => 'https://api.mistral.ai/v1',
    ];
    private const MAX_INPUT_CHARS = 8000; // par texte (offre, CV) : une offre ou un CV dépasse rarement cette taille

    public function __construct(
        private CacheInterface $cache,
        private ApiKeyCipher $cipher,
        ?string $apiKey,
        private int $dailyLimitPerUser,
        private int $dailyLimitTotal,
        private int $dailyLimitOwnKey,
        private HttpClientInterface $httpClient,
        private string $openAiModel,
        private string $mistralModel,
    ) {
        $this->apiKey = (string) $apiKey;
    }

    private string $apiKey;

    /** @throws CoverLetterException avec un message à afficher tel quel */
    public function write(User $user, string $title, string $company, string $description, string $cvText): string
    {
        $own = $this->userCredential($user);
        if ($own === null && $this->apiKey === '') {
            throw new CoverLetterException('Ajoute ta clé API (Claude, ChatGPT ou Mistral) dans ton profil pour générer des lettres.');
        }

        $description = mb_substr(trim($description), 0, self::MAX_INPUT_CHARS);
        $cvText = mb_substr(trim($cvText), 0, self::MAX_INPUT_CHARS);
        $signature = trim(($user->getFirstname() ?? '') . ' ' . ($user->getLastname() ?? ''));

        // Même offre, même CV : on ne repaie pas la même lettre (conservée 30 jours).
        $provider = $own['provider'] ?? 'anthropic';
        $cacheKey = 'letter_' . $user->getId() . '_' . hash('sha256', json_encode([$provider, $title, $company, $description, $cvText, $signature]));

        return $this->cache->get($cacheKey, function (ItemInterface $item) use ($user, $own, $provider, $title, $company, $description, $cvText, $signature) {
            $item->expiresAfter(30 * 86400);
            $this->checkQuota($user, $own !== null);
            $letter = $this->generate($provider, $own['key'] ?? $this->apiKey, $own !== null, $title, $company, $description, $cvText, $signature);
            // Seules les lettres réellement produites sont décomptées.
            if ($own !== null) {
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
        if ($this->userCredential($user) !== null) {
            return max(0, $this->dailyLimitOwnKey - $this->counter('own_' . $user->getId()));
        }
        if ($this->apiKey === '') {
            return 0;
        }
        $used = $this->counter('user_' . $user->getId());
        $usedTotal = $this->counter('total');

        return max(0, min($this->dailyLimitPerUser - $used, $this->dailyLimitTotal - $usedTotal));
    }

    /** Une lettre peut-elle être générée (clé personnelle, ou clé du serveur) ? */
    public function isAvailable(User $user): bool
    {
        return $this->userCredential($user) !== null || $this->apiKey !== '';
    }

    /**
     * Clé personnelle déchiffrée de l'utilisateur, ou null s'il n'en a pas.
     *
     * @return array{provider: string, key: string}|null
     */
    public function userCredential(User $user): ?array
    {
        $stored = $user->getAnthropicApiKeyEncrypted();
        if (!$stored || !$this->cipher->isConfigured()) {
            return null;
        }
        $plain = $this->cipher->decrypt($stored);
        if ($plain === null || $plain === '') {
            return null;
        }
        // Format « fournisseur:clé » ; les premières clés enregistrées (Anthropic seulement) n'ont pas de préfixe.
        if (preg_match('/^(anthropic|openai|mistral):(.+)$/s', $plain, $m)) {
            return ['provider' => $m[1], 'key' => $m[2]];
        }

        return ['provider' => 'anthropic', 'key' => $plain];
    }

    /** Valeur à chiffrer pour une clé personnelle. */
    public static function encodeCredential(string $provider, string $key): string
    {
        return $provider . ':' . $key;
    }

    /** @throws CoverLetterException si le format ne correspond pas au fournisseur */
    public static function checkKeyFormat(string $provider, string $key): void
    {
        $spec = self::PROVIDERS[$provider] ?? null;
        if ($spec === null) {
            throw new CoverLetterException('Fournisseur inconnu : choisis Claude, ChatGPT ou Mistral.');
        }
        if (!preg_match($spec['pattern'], $key)) {
            throw new CoverLetterException(sprintf('Ce n\'est pas une clé %s (format attendu : %s).', $spec['label'], $spec['example']));
        }
    }

    /**
     * Vérifie qu'une clé est acceptée par le fournisseur (liste des modèles : aucun jeton facturé).
     *
     * @throws CoverLetterException si la clé est refusée ou si la vérification est impossible
     */
    public function validateKey(string $provider, string $key): void
    {
        $label = self::PROVIDERS[$provider]['label'] ?? $provider;
        $refused = sprintf('Clé refusée par %s : vérifie-la sur sa console.', $label);
        $unavailable = 'Impossible de vérifier la clé pour le moment, réessaie plus tard.';

        if ($provider === 'anthropic') {
            try {
                (new Client(apiKey: $key))->models->list(limit: 1);
            } catch (AuthenticationException|PermissionDeniedException) {
                throw new CoverLetterException($refused);
            } catch (APIStatusException|APIConnectionException) {
                throw new CoverLetterException($unavailable);
            }

            return;
        }

        try {
            $status = $this->httpClient->request('GET', self::CHAT_APIS[$provider] . '/models', [
                'auth_bearer' => $key,
                'timeout' => 15,
            ])->getStatusCode();
        } catch (HttpExceptionInterface) {
            throw new CoverLetterException($unavailable);
        }
        if ($status === 401 || $status === 403) {
            throw new CoverLetterException($refused);
        }
        if ($status >= 400) {
            throw new CoverLetterException($unavailable);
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
            throw new CoverLetterException(sprintf('Limite d\'essai de %d lettres par jour atteinte. Ajoute ta clé API (Claude, ChatGPT ou Mistral) dans ton profil pour en générer davantage.', $this->dailyLimitPerUser));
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

    private function generate(string $provider, string $apiKey, bool $ownKey, string $title, string $company, string $description, string $cvText, string $signature): string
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
        $prompt = "<offre>\nPoste : {$title}\nEntreprise : {$company}\n\n{$description}\n</offre>\n\n<cv>\n{$cvText}\n</cv>";

        if ($provider !== 'anthropic') {
            return $this->generateWithChatApi($provider, $apiKey, $instructions, $prompt);
        }

        $client = new Client(apiKey: $apiKey);

        try {
            $message = $client->beta->messages->create(
                model: self::MODEL,
                maxTokens: 16000,
                system: $instructions,
                messages: [[
                    'role' => 'user',
                    'content' => $prompt,
                ]],
                // Rédaction courte et cadrée : peu de réflexion nécessaire, donc moins de jetons facturés.
                outputConfig: ['effort' => 'low'],
                // Si la demande est déclinée par un filtre de sécurité, l'API réessaie sur le modèle de repli prévu.
                betas: ['server-side-fallback-2026-07-01'],
                fallbacks: 'default',
            );
        } catch (AuthenticationException|PermissionDeniedException) {
            throw new CoverLetterException($ownKey
                ? 'Ta clé API Claude est refusée : vérifie-la ou remplace-la dans ton profil.'
                : 'Clé API Anthropic du serveur refusée.');
        } catch (PaymentRequiredException) {
            throw new CoverLetterException($ownKey
                ? 'Crédits épuisés sur ton compte Anthropic (Claude).'
                : 'Crédits d\'essai épuisés : ajoute ta clé API (Claude, ChatGPT ou Mistral) dans ton profil.');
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

    /** OpenAI et Mistral partagent le même format d'API (« chat completions »). */
    private function generateWithChatApi(string $provider, string $apiKey, string $instructions, string $prompt): string
    {
        $label = self::PROVIDERS[$provider]['label'];
        $body = [
            'model' => $provider === 'openai' ? $this->openAiModel : $this->mistralModel,
            'messages' => [
                ['role' => 'system', 'content' => $instructions],
                ['role' => 'user', 'content' => $prompt],
            ],
        ];
        // Les modèles OpenAI récents raisonnent avant de répondre : la marge couvre ces jetons.
        $body[$provider === 'openai' ? 'max_completion_tokens' : 'max_tokens'] = $provider === 'openai' ? 8000 : 2000;

        try {
            $response = $this->httpClient->request('POST', self::CHAT_APIS[$provider] . '/chat/completions', [
                'auth_bearer' => $apiKey,
                'json' => $body,
                'timeout' => 120,
            ]);
            $status = $response->getStatusCode();
            $data = $response->toArray(false);
        } catch (HttpExceptionInterface) {
            throw new CoverLetterException(sprintf('%s est indisponible pour le moment.', $label));
        }

        $error = (string) ($data['error']['message'] ?? $data['message'] ?? $data['detail'] ?? '');
        $code = (string) ($data['error']['code'] ?? $data['error']['type'] ?? '');
        if ($status === 401 || $status === 403) {
            throw new CoverLetterException(sprintf('Ta clé %s est refusée : vérifie-la ou remplace-la dans ton profil.', $label));
        }
        if ($status === 402 || $code === 'insufficient_quota') {
            throw new CoverLetterException(sprintf('Crédits épuisés sur ton compte %s.', $label));
        }
        if ($status === 429) {
            throw new CoverLetterException(sprintf('%s est très sollicité, réessaie dans une minute.', $label));
        }
        if ($status >= 400 && $status < 500) {
            throw new CoverLetterException(sprintf('Requête refusée par %s : %s', $label, mb_substr($error, 0, 200)));
        }
        if ($status >= 500) {
            throw new CoverLetterException(sprintf('%s est indisponible pour le moment.', $label));
        }

        $choice = $data['choices'][0] ?? [];
        if (($choice['finish_reason'] ?? '') === 'content_filter') {
            throw new CoverLetterException('La lettre n\'a pas pu être rédigée pour cette offre.');
        }
        $text = trim((string) ($choice['message']['content'] ?? ''));
        if ($text === '') {
            throw new CoverLetterException('La rédaction n\'a rien renvoyé, réessaie.');
        }

        return $text;
    }
}
