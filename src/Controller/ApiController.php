<?php

namespace App\Controller;

use App\Entity\CV;
use App\Repository\CVRepository;
use App\Repository\UserRepository;
use App\Entity\User;
use App\Service\ApiKeyCipher;
use App\Service\ApiService;
use App\Service\ApplicationPreparer;
use App\Service\JobImportException;
use App\Service\JobUrlImporter;
use App\Service\LinkedInApplicationsImporter;
use App\Service\CoverLetterException;
use App\Service\CoverLetterWriter;
use Doctrine\ORM\EntityManagerInterface;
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

    /** État de la clé API Anthropic personnelle : jamais la clé elle-même, seulement sa fin. */
    #[Route('/me/api_key', name: 'api_me_api_key', methods: ['GET'])]
    public function getApiKey(ApiKeyCipher $cipher, CoverLetterWriter $writer): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $stored = $user->getAnthropicApiKeyEncrypted();
        $plain = ($stored && $cipher->isConfigured()) ? $cipher->decrypt($stored) : null;

        return $this->json([
            'configured' => $plain !== null,
            'last4' => $plain !== null ? substr($plain, -4) : null,
            'available' => $cipher->isConfigured(),
            'lettersRemainingToday' => $writer->remainingToday($user),
        ]);
    }

    /** Enregistre la clé après l'avoir fait vérifier par l'API Anthropic. */
    #[Route('/me/api_key', name: 'api_me_api_key_save', methods: ['PUT'])]
    public function saveApiKey(Request $request, ApiKeyCipher $cipher, CoverLetterWriter $writer, EntityManagerInterface $em): JsonResponse
    {
        if (!$cipher->isConfigured()) {
            return $this->json(['error' => 'L\'enregistrement de clés n\'est pas activé sur ce serveur.'], 503);
        }
        $body = json_decode($request->getContent(), true) ?: [];
        $key = trim((string) ($body['apiKey'] ?? ''));
        if (!preg_match('/^sk-ant-[A-Za-z0-9_\-]{20,300}$/', $key)) {
            return $this->json(['error' => 'Ce n\'est pas une clé API Anthropic (elle commence par « sk-ant- »).'], 400);
        }

        try {
            $writer->validateKey($key);
        } catch (CoverLetterException $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }

        /** @var User $user */
        $user = $this->getUser();
        $user->setAnthropicApiKeyEncrypted($cipher->encrypt($key));
        $em->flush();

        return $this->json(['configured' => true, 'last4' => substr($key, -4), 'available' => true,
            'lettersRemainingToday' => $writer->remainingToday($user)]);
    }

    #[Route('/me/api_key', name: 'api_me_api_key_delete', methods: ['DELETE'])]
    public function deleteApiKey(CoverLetterWriter $writer, ApiKeyCipher $cipher, EntityManagerInterface $em): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $user->setAnthropicApiKeyEncrypted(null);
        $em->flush();

        return $this->json(['configured' => false, 'last4' => null, 'available' => $cipher->isConfigured(),
            'lettersRemainingToday' => $writer->remainingToday($user)]);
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
    public function prepareApplication(Request $request, ApplicationPreparer $preparer): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $body = json_decode($request->getContent(), true) ?: [];
        $title = trim((string) ($body['title'] ?? ''));
        $company = trim((string) ($body['company'] ?? ''));
        $description = (string) ($body['description'] ?? '');
        $url = isset($body['url']) && preg_match('#^https?://#i', (string) $body['url']) ? (string) $body['url'] : null;
        $cvId = isset($body['cv']) && is_numeric($body['cv']) ? (int) $body['cv'] : null;

        if ($title === '') {
            return $this->json(['error' => 'Le titre de l\'offre est requis.'], 400);
        }

        return $this->json($preparer->prepare($user, $title, $company, $description, $url, $cvId));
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
