<?php

namespace App\Service;

use App\Entity\JobSearchSettings;
use App\Model\ApiJob;
use DateTime;
use GuzzleHttp\Client;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;

class ApiService
{
    /** Nombre maximum de mots-clés recherchés (chaque mot-clé = un appel par API). */
    public const MAX_KEYWORDS = 5;

    private ?string $franceTravailToken = null;

    public function __construct(private JobSearchSettings $userApiSettings, private CacheInterface $cache)
    {
    }

    /**
     * Les mots-clés sont séparés par des virgules : "développeur angular, développeur php".
     * Les API exigent tous les mots d'une même recherche (ET), donc on lance une recherche
     * par mot-clé et on fusionne les résultats (OU entre les mots-clés).
     *
     * @return string[]
     */
    public static function splitKeywords(?string $what): array
    {
        $keywords = [];
        foreach (explode(',', (string) $what) as $keyword) {
            $keyword = trim(preg_replace('/\s+/u', ' ', $keyword));
            if ($keyword !== '' && !isset($keywords[mb_strtolower($keyword)])) {
                $keywords[mb_strtolower($keyword)] = $keyword;
            }
        }

        return array_slice(array_values($keywords), 0, self::MAX_KEYWORDS);
    }

    public function getJoobleJobs(?string $what = null)
    {
        $params = [
            'keywords' => $what ?? $this->userApiSettings->getWhat(),
            'location' => $this->userApiSettings->getCity()->getZipCode(),
            'radius' => $this->userApiSettings->getDistance(),
            "companysearch" => "false",
            "page" => "1",
        ];

        $url = 'https://fr.jooble.org/api/' . $_ENV['JOOBLE_API'];
        $response = $this->sendRequest($url, $params, [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ], 'post');

        if (empty($response)) {
            return $response;
        }

        return array_map(function ($job) {
            $apiJob = new ApiJob;
            $apiJob
                ->setSource('Jooble')
                ->setTitle($job['title'] ?? $apiJob->getNoInfoStr())
                ->setCompany($job['company'] ?? $apiJob->getNoInfoStr())
                ->setLocation($job['location'] ?? $apiJob->getNoInfoStr())
                ->setDescription(description: $job['snippet'] ?? $apiJob->getNoInfoStr())
                ->setLink($job['link'])
                ->setCreated($job['updated'])
                ->setId($job['id'])
                ->setTypeContrat($job['type'] ?? $apiJob->getNoInfoStr())
                ->setLogo('jooble.png')
            ;

            return $apiJob->getJobArray();
        }, $response['jobs']);
    }

    public function getAdzunaJobs(?string $what = null): array
    {
        $maxOldDays = intval($this->userApiSettings->getMaxDaysOld()) ?? 8;

        $params = [
            'results_per_page' => 50,
            'what' => $what ?? $this->userApiSettings->getWhat(),
            'where' => $this->userApiSettings->getCity()->getZipCode(),
            'what_exclude' => $this->userApiSettings->getWhatExclude(),
            'sort_by' => 'date',
            'distance' => $this->userApiSettings->getDistance(),
            'max_days_old' => $maxOldDays,
            'app_id' => $_ENV['ADZUNA_API_ID'],
            'app_key' => $_ENV['ADZUNA_API_KEY'],
        ];


        $url = 'https://api.adzuna.com/v1/api/jobs/fr/search/1';

        $response = $this->sendRequest($url, $params);

        if (empty($response)) {
            return $response;
        }
        return array_map(
            function ($job) {
                $apiJob = new ApiJob;
                $apiJob
                    ->setSource('Adzuna')
                    ->setTitle($job['title'] ?? $apiJob->getNoInfoStr())
                    ->setCompany($job['company']['display_name'] ?? $apiJob->getNoInfoStr())
                    ->setLocation(explode(',', $job['location']['display_name'])[0] ?? $apiJob->getNoInfoStr())
                    ->setDescription($job['description'] ?? $apiJob->getNoInfoStr())
                    ->setLink($job['redirect_url'] ?? '')
                    ->setCreated($job['created'])
                    ->setId($job['id'])
                    ->setTypeContrat($apiJob->getNoInfoStr())
                    ->setLogo('adzuna.png')

                ;

                return $apiJob->getJobArray();
            },
            $response['results']
        );
    }

    public function getFranceTravailJobs(?string $what = null): array
    {

        $ftMaxOlDays = [1, 3, 7, 14];

        $params = [
            'motsCles' => $what ?? $this->userApiSettings->getWhat(),      // Mot clé de recherche
            'commune' => $this->userApiSettings->getCity()->getInseeCode(),     // Localisation
            'what_exclude' => $this->userApiSettings->getWhatExclude(),
            'distance' => $this->userApiSettings->getDistance(),
            'publieeDepuis' => $this->findClosestValue(intval($this->userApiSettings->getMaxDaysOld()) ?? 8, $ftMaxOlDays)
        ];



        $url = 'https://api.francetravail.io/partenaire/offresdemploi/v2/offres/search';
        $headers = [
            'Accept' => 'application/json',
            // Un seul jeton pour toutes les recherches (une par mot-clé).
            'Authorization' => 'Bearer ' . ($this->franceTravailToken ??= $this->getFranceTravailAccessToken())
        ];


        $response = $this->sendRequest($url, $params, $headers);
        if (empty($response)) {
            return $response;
        }
        return array_map(function ($job) {
            $apiJob = new ApiJob;

            $link = 'https://candidat.francetravail.fr/offres/recherche/detail/' . $job['id'];

            if (isset($job['contact']['urlPostulation'])) {
                $link = $job['contact']['urlPostulation'];
            }

            $company = $apiJob->getNoInfoStr();

            if (isset($job['entreprise']['nom'])) {
                $company = $job['entreprise']['nom'];
            }
            $apiJob
                ->setSource('France travail')
                ->setTitle($job['intitule'] ?? $apiJob->getNoInfoStr())
                ->setCompany($company)
                ->setLocation(substr($job['lieuTravail']['libelle'], 4) ?? $apiJob->getNoInfoStr())
                ->setDescription($job['description'] ?? $apiJob->getNoInfoStr())
                ->setLink($link)
                ->setCreated($job['dateCreation'])
                ->setId($job['id'])
                ->setTypeContrat($job['typeContratLibelle'] ?? $apiJob->getNoInfoStr())
                ->setLogo('france_travail.webp')

            ;

            return $apiJob->getJobArray();
        }, $response['resultats']);
    }
    /**
     * Offres de Google Jobs via l'API JSearch (OpenWeb Ninja ou RapidAPI) : Google agrège Indeed, HelloWork,
     * Welcome to the Jungle, LinkedIn, les sites carrières des entreprises…
     * Sans clé (JSEARCH_API_KEY) ou en cas d'erreur (quota atteint…), la source est simplement ignorée.
     */
    /** Une source peut-elle être interrogée (clé présente sur le serveur) ? */
    public static function isSourceAvailable(string $functionName): bool
    {
        return match ($functionName) {
            'getGoogleJobs' => ($_ENV['JSEARCH_API_KEY'] ?? '') !== '',
            'getJoobleJobs' => ($_ENV['JOOBLE_API'] ?? '') !== '',
            'getAdzunaJobs' => ($_ENV['ADZUNA_API_ID'] ?? '') !== '' && ($_ENV['ADZUNA_API_KEY'] ?? '') !== '',
            default => method_exists(self::class, $functionName),
        };
    }

    public function getGoogleJobs(?string $what = null): array
    {
        $key = $_ENV['JSEARCH_API_KEY'] ?? '';
        if ($key === '') {
            return [];
        }

        $city = $this->userApiSettings->getCity()?->getLabel();
        $what = $what ?? $this->userApiSettings->getWhat();
        $days = intval($this->userApiSettings->getMaxDaysOld()) ?: 8;
        $params = [
            'query' => trim($what . ($city ? ' in ' . ucwords(mb_strtolower($city)) : '')),
            'country' => 'fr',
            'page' => 1,
            'num_pages' => 1,
            'date_posted' => $days <= 1 ? 'today' : ($days <= 3 ? '3days' : ($days <= 7 ? 'week' : 'month')),
        ];
        if ($this->userApiSettings->getDistance()) {
            $params['radius'] = $this->userApiSettings->getDistance();
        }

        try {
            // Clé OpenWeb Ninja (« ak_… », éditeur de JSearch) ou clé RapidAPI.
            $response = str_starts_with($key, 'ak_')
                ? $this->sendRequest('https://api.openwebninja.com/jsearch/search', $params, [
                    'x-api-key' => $key,
                    'Accept' => 'application/json',
                ])
                : $this->sendRequest('https://jsearch.p.rapidapi.com/search', $params, [
                    'X-RapidAPI-Key' => $key,
                    'X-RapidAPI-Host' => 'jsearch.p.rapidapi.com',
                    'Accept' => 'application/json',
                ]);
        } catch (\Throwable) {
            return [];
        }

        $exclude = self::splitKeywords($this->userApiSettings->getWhatExclude());
        $jobs = [];
        foreach ($response['data'] ?? [] as $job) {
            $title = (string) ($job['job_title'] ?? '');
            if ($title === '' || empty($job['job_apply_link'])) {
                continue;
            }
            foreach ($exclude as $word) {
                if (mb_stripos($title, $word) !== false) {
                    continue 2;
                }
            }
            $apiJob = new ApiJob;
            $location = trim(($job['job_city'] ?? '') ?: ($job['job_state'] ?? ''));
            $apiJob
                // Le site d'origine (Indeed, Welcome to the Jungle…) est plus parlant que « Google ».
                ->setSource($job['job_publisher'] ?? 'Google Jobs')
                ->setTitle($title)
                ->setCompany($job['employer_name'] ?? $apiJob->getNoInfoStr())
                ->setLocation($location !== '' ? $location : $apiJob->getNoInfoStr())
                ->setDescription($job['job_description'] ?? $apiJob->getNoInfoStr())
                ->setLink($job['job_apply_link'])
                ->setCreated($job['job_posted_at_datetime_utc'] ?? 'now')
                ->setId('gj_' . ($job['job_id'] ?? md5($job['job_apply_link'])))
                ->setTypeContrat($job['job_employment_type'] ?? $apiJob->getNoInfoStr())
                ->setLogo('')
            ;
            $jobs[] = $apiJob->getJobArray();
        }

        return $jobs;
    }

    private function sendRequest(string $url, array $params = [], array $headers = [], $method = 'get'): array
    {
        $client = new Client();

        try {
            $response = $client->$method($url, [
                'query' => $method === 'get' ? $params : '',
                'headers' => $headers,
                'json' => $method === 'post' ? $params : []
            ]);

            $responseData = json_decode($response->getBody()->getContents(), true) ?? [];

            return $responseData;
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            throw new \RuntimeException('Erreur lors de l\'appel à l\'API : ' . $e->getMessage());
        }
    }

    /** Public et statique pour être réutilisé par JobUrlImporter (lecture d'une offre par son id). */
    public static function getFranceTravailAccessToken(): string
    {
        $url = 'https://entreprise.francetravail.fr/connexion/oauth2/access_token?realm=partenaire';

        $clientId = $_ENV['FRANCE_TRAVAIL_API_ID'];
        $clientSecret = $_ENV['FRANCE_TRAVAIL_API_KEY'];
        $grantType = 'client_credentials';

        $client = new Client();

        try {
            $response = $client->post($url, [
                'headers' => [
                    'Content-Type' => 'application/x-www-form-urlencoded',
                ],
                'form_params' => [
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'grant_type' => $grantType,
                    'scope' => 'api_offresdemploiv2 o2dsoffre'
                ],
            ]);

            $responseData = json_decode($response->getBody()->getContents(), true);

            return $responseData['access_token']; // Retourne le token d'accès
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            throw new \RuntimeException('Erreur lors de l\'appel à l\'API : ' . $e->getMessage());
        }
    }

    public function getUserApiJobResults()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizers = new ObjectNormalizer($classMetadataFactory);
        $serializer = new Serializer([$normalizers]);
        $serializedUserjobApiSettings = $serializer->normalize($this->userApiSettings, null, ['groups' => ['apiSettingsGroup']]);

        $secondsUntilMidnight = (new DateTime('tomorrow midnight'))->getTimestamp() - (new DateTime())->getTimestamp();

        // Les paramètres font partie de la clé : modifier sa recherche crée une nouvelle
        // entrée en cache au lieu de rappeler les API à chaque requête jusqu'à minuit.
        // Les sources choisies font aussi partie de la clé : en cocher une nouvelle relance la recherche.
        $sourceIds = array_map(fn ($service) => $service->getId(), $this->userApiSettings->getJobApiServices()->toArray());
        sort($sourceIds);
        $cacheKey = 'user_api_' . $this->userApiSettings->getUser()->getId() . '_' . md5(json_encode([$serializedUserjobApiSettings, $sourceIds]));

        $jobs = $this->cache->get($cacheKey, function (ItemInterface $item) use ($secondsUntilMidnight) {
            $item->expiresAfter($secondsUntilMidnight);

            $keywords = self::splitKeywords($this->userApiSettings->getWhat()) ?: [''];
            $response = [];

            foreach ($this->userApiSettings->getJobApiServices() as $userJobApiService) {
                $functionName = $userJobApiService->getFunctionName();

                if (!method_exists($this, $functionName)) {
                    $response[] = [$userJobApiService->getName() => 'Méthode inexistante: ' . $functionName];
                    continue;
                }

                foreach ($keywords as $keyword) {
                    foreach ($this->{$functionName}($keyword) as $job) {
                        // Une même offre peut ressortir pour plusieurs mots-clés.
                        $key = ($job['source'] ?? '') . '|' . ($job['id'] ?? $job['link'] ?? count($response));
                        $response[$key] ??= $job;
                    }
                }
            }

            return array_values($response);
        });

        $jobs = array_values(array_filter($jobs, fn ($job) => isset($job['created'])));

        usort($jobs, fn ($jobA, $jobB) => $jobB['created'] <=> $jobA['created']);

        return array_map(function ($job) {
            $job['created'] = $job['created']->format('d/m/y');

            return $job;
        }, $jobs);
    }

    private function findClosestValue($value, $array)
    {
        $closest = null;
        $minDiff = PHP_INT_MAX;

        foreach ($array as $item) {
            $diff = abs($item - $value);
            if ($diff < $minDiff) {
                $minDiff = $diff;
                $closest = $item;
            }
        }

        return $closest;
    }
}
