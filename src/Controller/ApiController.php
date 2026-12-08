<?php

namespace App\Controller;

use App\Entity\CV;
use App\Repository\CVRepository;
use App\Repository\UserRepository;
use App\Entity\User;
use App\Service\ApiKeyCipher;
use App\Repository\JobApiServicesRepository;
use App\Service\ApiService;
use App\Service\ApplicationPreparer;
use App\Service\JobImportException;
use App\Service\JobUrlImporter;
use App\Service\LinkedInApplicationsImporter;
use App\Service\CoverLetterException;
use App\Service\CoverLetterWriter;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Cache\CacheInterface;

#[Route('/api')]
final class ApiController extends AbstractController
{
    /** Changement de mot de passe : le mot de passe actuel est exigé. */
    #[Route('/me/password', name: 'api_me_password', methods: ['POST'])]
    public function changePassword(Request $request, UserPasswordHasherInterface $hasher, EntityManagerInterface $em): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $body = json_decode($request->getContent(), true) ?: [];
        $current = (string) ($body['currentPassword'] ?? '');
        $new = (string) ($body['newPassword'] ?? '');

        if (!$hasher->isPasswordValid($user, $current)) {
            return $this->json(['error' => 'Mot de passe actuel incorrect.'], 400);
        }
        if (mb_strlen($new) < 8) {
            return $this->json(['error' => 'Le nouveau mot de passe doit faire au moins 8 caractères.'], 400);
        }
        if ($new === $current) {
            return $this->json(['error' => 'Le nouveau mot de passe doit être différent de l\'actuel.'], 400);
        }

        $user->setPassword($hasher->hashPassword($user, $new));
        $em->flush();

        return $this->json(['success' => true]);
    }

    /** État de la clé API personnelle (Claude, ChatGPT ou Mistral) : jamais la clé elle-même, seulement sa fin. */
    #[Route('/me/api_key', name: 'api_me_api_key', methods: ['GET'])]
    public function getApiKey(ApiKeyCipher $cipher, CoverLetterWriter $writer): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->json($this->apiKeyStatus($user, $cipher, $writer));
    }

    /** Enregistre la clé après l'avoir fait vérifier par le fournisseur. */
    #[Route('/me/api_key', name: 'api_me_api_key_save', methods: ['PUT'])]
    public function saveApiKey(Request $request, ApiKeyCipher $cipher, CoverLetterWriter $writer, EntityManagerInterface $em): JsonResponse
    {
        if (!$cipher->isConfigured()) {
            return $this->json(['error' => 'L\'enregistrement de clés n\'est pas activé sur ce serveur.'], 503);
        }
        $body = json_decode($request->getContent(), true) ?: [];
        $provider = (string) ($body['provider'] ?? 'anthropic');
        $key = trim((string) ($body['apiKey'] ?? ''));

        try {
            CoverLetterWriter::checkKeyFormat($provider, $key);
            $writer->validateKey($provider, $key);
        } catch (CoverLetterException $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }

        /** @var User $user */
        $user = $this->getUser();
        $user->setAnthropicApiKeyEncrypted($cipher->encrypt(CoverLetterWriter::encodeCredential($provider, $key)));
        $em->flush();

        return $this->json($this->apiKeyStatus($user, $cipher, $writer));
    }

    #[Route('/me/api_key', name: 'api_me_api_key_delete', methods: ['DELETE'])]
    public function deleteApiKey(CoverLetterWriter $writer, ApiKeyCipher $cipher, EntityManagerInterface $em): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $user->setAnthropicApiKeyEncrypted(null);
        $em->flush();

        return $this->json($this->apiKeyStatus($user, $cipher, $writer));
    }

    private function apiKeyStatus(User $user, ApiKeyCipher $cipher, CoverLetterWriter $writer): array
    {
        $own = $writer->userCredential($user);

        return [
            'configured' => $own !== null,
            'provider' => $own['provider'] ?? null,
            'last4' => $own !== null ? substr($own['key'], -4) : null,
            'available' => $cipher->isConfigured(),
            'lettersRemainingToday' => $writer->remainingToday($user),
            'providers' => array_map(fn ($id, $p) => ['id' => $id, 'label' => $p['label'], 'console' => $p['console'], 'example' => $p['example']],
                array_keys(CoverLetterWriter::PROVIDERS), CoverLetterWriter::PROVIDERS),
        ];
    }

    /** Plateformes de recherche d'offres, avec celles que l'utilisateur a choisies. */
    #[Route('/me/job_sources', name: 'api_me_job_sources', methods: ['GET'])]
    public function getJobSources(JobApiServicesRepository $repository): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->json($this->jobSourcesFor($user, $repository));
    }

    #[Route('/me/job_sources', name: 'api_me_job_sources_save', methods: ['PUT'])]
    public function saveJobSources(Request $request, JobApiServicesRepository $repository, EntityManagerInterface $em): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $settings = $user->getJobSearchSettings();
        if (!$settings) {
            return $this->json(['error' => 'Enregistre d\'abord tes préférences de recherche.'], 400);
        }
        $body = json_decode($request->getContent(), true) ?: [];
        $wanted = array_map('intval', (array) ($body['ids'] ?? []));
        if (!$wanted) {
            return $this->json(['error' => 'Choisis au moins une plateforme.'], 400);
        }

        foreach ($repository->findAll() as $service) {
            $selected = in_array($service->getId(), $wanted, true) && ApiService::isSourceAvailable($service->getFunctionName());
            if ($selected) {
                $service->addJobSearchSetting($settings);
            } else {
                $service->removeJobSearchSetting($settings);
            }
        }
        $em->flush();
        $em->refresh($settings);

        return $this->json($this->jobSourcesFor($user, $repository));
    }

    private function jobSourcesFor(User $user, JobApiServicesRepository $repository): array
    {
        $selected = [];
        foreach ($user->getJobSearchSettings()?->getJobApiServices() ?? [] as $service) {
            $selected[$service->getId()] = true;
        }
        $sources = [];
        $seen = [];
        foreach ($repository->findBy([], ['id' => 'ASC']) as $service) {
            // Une même plateforme enregistrée deux fois n'apparaît qu'une fois.
            if (isset($seen[$service->getFunctionName()])) {
                continue;
            }
            $seen[$service->getFunctionName()] = true;
            $sources[] = [
                'id' => $service->getId(),
                'name' => $service->getName(),
                'description' => $service->getDescription(),
                'url' => $service->getUrl(),
                'enabled' => isset($selected[$service->getId()]),
                'available' => ApiService::isSourceAvailable($service->getFunctionName()),
            ];
        }

        return $sources;
    }

    #[Route('/cv', name: 'api_cv_list', methods: ['GET'])]
    public function getCvList(CVRepository $cvRepository, Security $security): JsonResponse
    {
        $cvs = $cvRepository->findBy(['user' => $security->getUser()]);
        $data = array_map(fn(CV $cv) => [
            'id'      => $cv->getId(),
            'title'   => $cv->getTitle(),
            'cvName'  => $cv->getCVName(),
            'cvSize'  => $cv->getCVSize(),
        ], $cvs);
        return $this->json($data);
    }

    #[Route('/cv', name: 'api_cv_upload', methods: ['POST'])]
    public function uploadCv(Request $request, Security $security, EntityManagerInterface $em): JsonResponse
    {
        $file  = $request->files->get('cvFile');
        $title = $request->request->get('title', 'CV');

        if (!$file) {
            return $this->json(['error' => 'Fichier requis'], 400);
        }

        $cv = new CV();
        $cv->setUser($security->getUser());
        $cv->setTitle($title);
        $cv->setCVFile($file);

        $em->persist($cv);
        $em->flush();

        return $this->json([
            'id'     => $cv->getId(),
            'title'  => $cv->getTitle(),
            'cvName' => $cv->getCVName(),
            'cvSize' => $cv->getCVSize(),
        ], 201);
    }

    #[Route('/cv/{id}', name: 'api_cv_delete', methods: ['DELETE'])]
    public function deleteCv(int $id, CVRepository $cvRepository, Security $security, EntityManagerInterface $em): JsonResponse
    {
        $cv = $cvRepository->find($id);
        if (!$cv || $cv->getUser() !== $security->getUser()) {
            return $this->json(['error' => 'CV introuvable ou accès refusé'], 403);
        }
        $em->remove($cv);
        $em->flush();
        return $this->json(null, 204);
    }

    #[Route('/job_alert', name: 'api_job_alert', methods: ['GET'])]
    public function jobAlert(Security $security, UserRepository $userRepository, CacheInterface $cache): JsonResponse
    {
        $user = $userRepository->findOneBy(['email' => $security->getUser()->getUserIdentifier()]);
        $userJobApiSettings = $user->getJobSearchSettings();

        if (!$userJobApiSettings || !count($userJobApiSettings->getJobApiServices())) {
            return $this->json(['error' => 'Aucun profil de recherche configuré.'], 400);
        }

        $apiService = new ApiService($userJobApiSettings, $cache);
        $results = $apiService->getUserApiJobResults();

        return $this->json(['jobs' => $results]);
    }

    #[Route('/job_import', name: 'api_job_import', methods: ['POST'])]
    public function importJobFromUrl(Request $request, JobUrlImporter $importer): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $url = is_array($data) ? ($data['url'] ?? null) : null;

        if (!is_string($url) || trim($url) === '') {
            return $this->json(['error' => 'Le paramètre url est requis.'], 400);
        }

        try {
            return $this->json($importer->import($url));
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        } catch (JobImportException $e) {
            return $this->json(['error' => $e->getMessage()], 422);
        }
    }

    /** Import de l'historique des candidatures depuis l'export de données LinkedIn (CSV ou .zip). */
    #[Route('/job_import/linkedin', name: 'api_job_import_linkedin', methods: ['POST'])]
    public function importLinkedInApplications(Request $request, Security $security, LinkedInApplicationsImporter $importer): JsonResponse
    {
        $user = $security->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Utilisateur introuvable.'], 403);
        }

        $files = $request->files->get('files') ?? [];
        $files = array_values(array_filter(is_array($files) ? $files : [$files], fn ($f) => $f && $f->isValid()));
        if (!$files) {
            return $this->json(['error' => 'Envoie le fichier « Job Applications.csv » ou l\'archive .zip de ton export LinkedIn.'], 400);
        }

        return $this->json($importer->import($user, $files));
    }

    /**
     * Prépare une candidature à une offre : description complète, CV le plus pertinent
     * et lettre de motivation. Rien n'est envoyé : l'utilisateur relit puis postule lui-même.
     */
    #[Route('/application/prepare', name: 'api_application_prepare', methods: ['POST'])]
    public function prepareApplication(Request $request, ApplicationPreparer $preparer, LoggerInterface $logger): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $body = json_decode($request->getContent(), true) ?: [];
        $title = trim((string) ($body['title'] ?? ''));
        $company = trim((string) ($body['company'] ?? ''));
        $description = (string) ($body['description'] ?? '');
        $url = isset($body['url']) && preg_match('#^https?://#i', (string) $body['url']) ? (string) $body['url'] : null;
        $cvId = isset($body['cv']) && is_numeric($body['cv']) ? (int) $body['cv'] : null;
        $withLetter = ($body['withLetter'] ?? true) !== false;

        if ($title === '') {
            return $this->json(['error' => 'Le titre de l\'offre est requis.'], 400);
        }

        try {
            return $this->json($preparer->prepare($user, $title, $company, $description, $url, $cvId, $withLetter));
        } catch (\Throwable $e) {
            $logger->error('Préparation de candidature impossible', ['exception' => $e]);

            return $this->json(['error' => sprintf('Préparation impossible (%s : %s)',
                (new \ReflectionClass($e))->getShortName(), mb_substr($e->getMessage(), 0, 300))], 500);
        }
    }

    #[Route('/generate_cover_letter', name: 'api_generate_cover_letter', methods: ['POST'])]
    public function generateCoverLetter(Security $security, CVRepository $cvRepository, Request $request, ParameterBagInterface $params, CoverLetterWriter $writer): JsonResponse
    {
        $data = json_decode($request->getContent(), true) ?: [];
        $jobDescription = $data['jobDescription'] ?? null;
        $cvId = $data['cv'] ?? null;

        if (!$cvId || !$jobDescription) {
            return $this->json(['error' => 'Les paramètres jobDescription et cv sont requis.'], 400);
        }

        $cv = $cvRepository->find($cvId);
        if (!$cv || $cv->getUser() !== $security->getUser()) {
            return $this->json(['error' => 'CV introuvable ou accès refusé.'], 403);
        }

        $cvFilePath = $params->get('kernel.project_dir') . '/public/uploads/cv/' . $cv->getCVName();
        if (!file_exists($cvFilePath)) {
            return $this->json(['error' => 'Fichier CV introuvable.'], 404);
        }

        try {
            $coverLetter = $writer->write($this->getUser(), (string) ($data['title'] ?? ''), (string) ($data['company'] ?? ''),
                (string) $jobDescription, $writer->extractCvText($cvFilePath));

            return $this->json(['coverLetter' => $coverLetter]);
        } catch (CoverLetterException $e) {
            return $this->json(['error' => $e->getMessage()], 503);
        }
    }
}
