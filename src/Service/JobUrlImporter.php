<?php

namespace App\Service;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Pré-remplit une candidature à partir de l'URL d'une offre.
 *
 * Lit en priorité le bloc JSON-LD schema.org "JobPosting" que la plupart des
 * sites d'emploi publient pour Google for Jobs, puis se rabat sur les balises
 * Open Graph / <title> si ce bloc est absent.
 */
class JobUrlImporter
{
    private const MAX_BYTES = 3_000_000;
    private const MAX_DESCRIPTION = 20_000;

    /** Domaine => nom de source (comparé ensuite aux JobSource côté front). */
    private const DOMAIN_SOURCES = [
        'linkedin.' => 'LinkedIn',
        'indeed.' => 'Indeed',
        'welcometothejungle.' => 'Welcome to the Jungle',
        'hellowork.' => 'Hellowork',
        'apec.fr' => 'Apec',
        'francetravail.fr' => 'France Travail',
        'pole-emploi.fr' => 'Pôle Emploi',
        'cadremploi.' => 'Cadremploi',
        'meteojob.' => 'Meteojob',
        'glassdoor.' => 'Glassdoor',
        'monster.' => 'Monster',
        'jobteaser.' => 'JobTeaser',
        'jooble.' => 'Jooble',
        'adzuna.' => 'Adzuna',
        'optioncarriere.' => 'Optioncarriere',
        'jobijoba.' => 'Jobijoba',
        'free-work.' => 'Free-Work',
        'malt.' => 'Malt',
        'remotive.' => 'Remotive',
        'remoteok.' => 'RemoteOK',
        'weworkremotely.' => 'WeWorkRemotely',
    ];

    private HttpClientInterface $client;

    public function __construct(?HttpClientInterface $client = null)
    {
        // NoPrivateNetworkHttpClient refuse toute IP privée / loopback / réservée,
        // redirections comprises : l'URL vient de l'utilisateur (protection SSRF).
        $this->client = new NoPrivateNetworkHttpClient($client ?? HttpClient::create());
    }

    /**
     * @return array{title: ?string, recruiter: ?string, offerDescription: ?string, location: ?string, contractType: ?string, url: string, sourceName: ?string, structured: bool}
     */
    public function import(string $rawUrl): array
    {
        $url = $this->normalizeUrl($rawUrl);

        $data = $this->fromFranceTravailApi($url);
        if ($data === null) {
            $html = $this->fetch($url);
            $data = $this->fromJsonLd($html)
                ?? (str_contains((string) parse_url($url, PHP_URL_HOST), 'linkedin.') ? $this->fromLinkedIn($html) : null)
                ?? $this->fromMeta($html);
        }
        $data['url'] = $url;
        $data['sourceName'] = $this->guessSource($url);

        return $data;
    }

    /** Valide l'URL et ramène les URLs de liste LinkedIn / Indeed vers la page de l'offre. */
    public function normalizeUrl(string $rawUrl): string
    {
        $url = trim($rawUrl);
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new \InvalidArgumentException('URL invalide : elle doit commencer par http:// ou https://.');
        }

        parse_str($parts['query'] ?? '', $query);

        // linkedin.com/jobs/search/?currentJobId=123 → linkedin.com/jobs/view/123
        if (str_contains($host, 'linkedin.')) {
            if (!empty($query['currentJobId']) && ctype_digit((string) $query['currentJobId'])) {
                return 'https://www.linkedin.com/jobs/view/' . $query['currentJobId'] . '/';
            }
            if (preg_match('#/jobs/view/(?:[^/]*-)?(\d+)#', $parts['path'] ?? '', $m)) {
                return 'https://www.linkedin.com/jobs/view/' . $m[1] . '/';
            }
        }

        // fr.indeed.com/emplois?...&vjk=abc → fr.indeed.com/viewjob?jk=abc
        if (str_contains($host, 'indeed.')) {
            $jk = $query['jk'] ?? $query['vjk'] ?? null;
            if (is_string($jk) && preg_match('/^[a-f0-9]+$/i', $jk)) {
                return 'https://' . $host . '/viewjob?jk=' . $jk;
            }
        }

        return $url;
    }

    private function fetch(string $url): string
    {
        try {
            $response = $this->client->request('GET', $url, [
                'timeout' => 10,
                'max_duration' => 20,
                'max_redirects' => 5,
                'headers' => [
                    'User-Agent' => 'Mozilla/5.0 (compatible; JobTrackingImporter/1.0)',
                    'Accept' => 'text/html,application/xhtml+xml',
                    'Accept-Language' => 'fr-FR,fr;q=0.9,en;q=0.8',
                ],
            ]);

            $status = $response->getStatusCode();
            if ($status >= 400) {
                throw new JobImportException(sprintf(
                    'Le site a refusé l\'accès (HTTP %d). Certains sites (Indeed, LinkedIn…) bloquent la lecture automatique : remplis les champs à la main.',
                    $status
                ));
            }

            $html = '';
            foreach ($this->client->stream($response) as $chunk) {
                $html .= $chunk->getContent();
                if (strlen($html) > self::MAX_BYTES) {
                    $response->cancel();
                    break;
                }
            }

            return $html;
        } catch (JobImportException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new JobImportException('Impossible de lire cette page : ' . $e->getMessage(), 0, $e);
        }
    }

    private function fromJsonLd(string $html): ?array
    {
        // Le "+" est parfois encodé en entité HTML (Hellowork : application/ld&#x2B;json).
        if (!preg_match_all('#<script[^>]+type=["\']application/ld(?:\+|&\#x2B;|&\#43;)json["\'][^>]*>(.*?)</script>#is', $html, $matches)) {
            return null;
        }

        foreach ($matches[1] as $json) {
            $decoded = json_decode(html_entity_decode(trim($json), ENT_QUOTES | ENT_HTML5, 'UTF-8'), true)
                ?? json_decode(trim($json), true);
            $posting = is_array($decoded) ? $this->findJobPosting($decoded) : null;
            if ($posting === null) {
                continue;
            }

            $org = $posting['hiringOrganization'] ?? null;
            $recruiter = is_array($org) ? ($org['name'] ?? null) : (is_string($org) ? $org : null);

            return [
                'title' => $this->clean($posting['title'] ?? $posting['name'] ?? null),
                'recruiter' => $this->clean($recruiter),
                'offerDescription' => $this->htmlToText($posting['description'] ?? null),
                'location' => $this->extractLocation($posting),
                'contractType' => $this->extractContract($posting['employmentType'] ?? null),
                'structured' => true,
            ];
        }

        return null;
    }

    private function findJobPosting(array $node): ?array
    {
        $type = $node['@type'] ?? null;
        if ($type === 'JobPosting' || (is_array($type) && in_array('JobPosting', $type, true))) {
            return $node;
        }
        foreach ($node as $child) {
            if (is_array($child) && ($found = $this->findJobPosting($child)) !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Les pages d'offres France Travail chargent leur contenu en JavaScript :
     * on passe par l'API officielle (déjà utilisée pour les alertes) avec l'identifiant de l'offre.
     */
    private function fromFranceTravailApi(string $url): ?array
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (!str_contains($host, 'francetravail.fr') && !str_contains($host, 'pole-emploi.fr')) {
            return null;
        }
        if (!preg_match('#/detail/([0-9A-Z]{6,10})\b#', (string) parse_url($url, PHP_URL_PATH), $m)
            || empty($_ENV['FRANCE_TRAVAIL_API_ID'])) {
            return null;
        }

        try {
            $job = $this->client->request('GET', 'https://api.francetravail.io/partenaire/offresdemploi/v2/offres/' . $m[1], [
                'timeout' => 10,
                'headers' => [
                    'Accept' => 'application/json',
                    'Authorization' => 'Bearer ' . ApiService::getFranceTravailAccessToken(),
                ],
            ])->toArray();
        } catch (\Throwable) {
            return null; // on retombe sur la lecture de la page
        }

        $location = $job['lieuTravail']['libelle'] ?? null;
        if (is_string($location)) {
            $location = preg_replace('/^\d{2,3} - /', '', $location); // "69 - VILLEURBANNE" → "VILLEURBANNE"
        }

        return [
            'title' => $this->clean($job['intitule'] ?? null),
            'recruiter' => $this->clean($job['entreprise']['nom'] ?? null),
            'offerDescription' => $this->htmlToText($job['description'] ?? null),
            'location' => $this->clean($location),
            'contractType' => $this->clean($job['typeContratLibelle'] ?? null),
            'structured' => true,
        ];
    }

    /** Page publique d'une offre LinkedIn (pas de JSON-LD pour les visiteurs non connectés). */
    private function fromLinkedIn(string $html): ?array
    {
        $doc = new \DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET);
        libxml_clear_errors();
        $xpath = new \DOMXPath($doc);

        $first = function (string $class) use ($xpath): ?\DOMNode {
            $nodes = $xpath->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' $class ')]");

            return $nodes && $nodes->length ? $nodes->item(0) : null;
        };

        $title = $first('top-card-layout__title')?->textContent;
        if ($title === null) {
            return null;
        }

        $descNode = $first('show-more-less-html__markup');
        $description = $descNode ? $this->htmlToText($doc->saveHTML($descNode)) : null;

        $contract = null;
        foreach ($xpath->query("//*[contains(@class, 'description__job-criteria-item')]") ?: [] as $item) {
            $label = trim($xpath->query(".//*[contains(@class, 'description__job-criteria-subheader')]", $item)->item(0)?->textContent ?? '');
            if (in_array($label, ['Employment type', "Type d’emploi", "Type d'emploi"], true)) {
                $contract = trim($xpath->query(".//*[contains(@class, 'description__job-criteria-text')]", $item)->item(0)?->textContent ?? '');
            }
        }

        return [
            'title' => $this->clean($title),
            'recruiter' => $this->clean($first('topcard__org-name-link')?->textContent),
            'offerDescription' => $description,
            'location' => $this->clean($first('topcard__flavor--bullet')?->textContent),
            'contractType' => $contract ? $this->extractContract(str_replace('-', '_', $contract)) : null,
            'structured' => true,
        ];
    }

    private function fromMeta(string $html): array
    {
        $meta = function (string $property) use ($html): ?string {
            $p = preg_quote($property, '#');
            if (preg_match('#<meta[^>]+(?:property|name)=["\']' . $p . '["\'][^>]+content=(["\'])(.*?)\1#is', $html, $m)
                || preg_match('#<meta[^>]+content=(["\'])(.*?)\1[^>]+(?:property|name)=["\']' . $p . '["\']#is', $html, $m)) {
                return $m[2];
            }

            return null;
        };

        $title = $meta('og:title');
        if ($title === null && preg_match('#<title[^>]*>(.*?)</title>#is', $html, $m)) {
            $title = $m[1];
        }

        return [
            'title' => $this->clean($title),
            'recruiter' => null,
            'offerDescription' => $this->clean($meta('og:description') ?? $meta('description')),
            'location' => null,
            'contractType' => null,
            'structured' => false,
        ];
    }

    private function extractLocation(array $posting): ?string
    {
        $locations = $posting['jobLocation'] ?? null;
        if (!is_array($locations)) {
            return ($posting['jobLocationType'] ?? null) === 'TELECOMMUTE' ? 'Télétravail' : null;
        }
        if (!array_is_list($locations)) {
            $locations = [$locations];
        }

        $names = [];
        foreach ($locations as $loc) {
            $address = is_array($loc) ? ($loc['address'] ?? null) : null;
            if (is_string($address)) {
                $names[] = $address;
            } elseif (is_array($address)) {
                $names[] = $address['addressLocality'] ?? $address['addressRegion'] ?? $address['addressCountry'] ?? null;
            }
        }
        $names = array_values(array_unique(array_filter(array_map(fn ($n) => is_string($n) ? $this->clean($n) : null, $names))));

        return $names ? implode(', ', $names) : null;
    }

    private function extractContract(mixed $employmentType): ?string
    {
        $labels = [
            'FULL_TIME' => 'Temps plein', 'PART_TIME' => 'Temps partiel', 'CONTRACTOR' => 'Freelance',
            'TEMPORARY' => 'CDD / Intérim', 'INTERN' => 'Stage', 'VOLUNTEER' => 'Bénévolat',
            'PER_DIEM' => 'À la journée', 'OTHER' => 'Autre',
        ];
        $types = is_array($employmentType) ? $employmentType : [$employmentType];
        $out = [];
        foreach ($types as $t) {
            if (is_string($t) && $t !== '') {
                $out[] = $labels[strtoupper($t)] ?? $t;
            }
        }

        return $out ? implode(', ', array_unique($out)) : null;
    }

    private function guessSource(string $url): ?string
    {
        $host = strtolower(parse_url($url, PHP_URL_HOST) ?? '');
        foreach (self::DOMAIN_SOURCES as $needle => $name) {
            if (str_contains($host, $needle)) {
                return $name;
            }
        }

        return null;
    }

    private function htmlToText(mixed $html): ?string
    {
        if (!is_string($html) || trim($html) === '') {
            return null;
        }
        // Certains sites encodent deux fois le HTML de la description.
        $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $html = preg_replace('#<\s*(br|/p|/div|/li|/h[1-6])[^>]*>#i', "\n", $html);
        $html = preg_replace('#<\s*li[^>]*>#i', '• ', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t\x{00A0}]+/u", ' ', $text);
        $text = preg_replace("/ *\n */", "\n", $text);
        $text = trim(preg_replace("/\n{3,}/", "\n\n", $text));

        return mb_substr($text, 0, self::MAX_DESCRIPTION) ?: null;
    }

    private function clean(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return $value === '' ? null : mb_substr($value, 0, 255);
    }
}
