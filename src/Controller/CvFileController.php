<?php

namespace App\Controller;

use App\Entity\CV;
use App\Entity\User;
use App\Repository\CVRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Consultation, téléchargement et partage des CV.
 *
 * Les fichiers ne sont lus que par ces routes : la propriétaire depuis l'app (connectée),
 * un recruteur via un lien de partage signé qui expire. Le lien ne dépend d'aucune donnée en base :
 * il est signé avec le secret de l'application et devient invalide si le CV est supprimé ou remplacé.
 */
final class CvFileController extends AbstractController
{
    private const SHARE_DAYS = [7, 30, 90];

    public function __construct(
        private CVRepository $cvRepository,
        #[Autowire('%kernel.project_dir%/public/uploads/cv')] private string $cvDirectory,
        #[Autowire('%kernel.secret%')] private string $secret,
    ) {
    }

    /** Le CV de l'utilisateur connecté, affiché dans le navigateur ou téléchargé (?download=1). */
    #[Route('/api/cv/{id}/file', name: 'api_cv_file', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function view(int $id, Request $request): Response
    {
        $cv = $this->ownCv($id);
        if (!$cv) {
            return $this->json(['error' => 'CV introuvable'], 404);
        }

        return $this->serve($cv, $request->query->getBoolean('download'));
    }

    /** Crée un lien de partage valable quelques jours, à envoyer à un recruteur. */
    #[Route('/api/cv/{id}/share', name: 'api_cv_share', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function share(int $id, Request $request): JsonResponse
    {
        $cv = $this->ownCv($id);
        if (!$cv) {
            return $this->json(['error' => 'CV introuvable'], 404);
        }
        $body = json_decode($request->getContent(), true) ?: [];
        $days = (int) ($body['days'] ?? 30);
        if (!in_array($days, self::SHARE_DAYS, true)) {
            $days = 30;
        }
        $expires = (new \DateTimeImmutable('today'))->modify("+{$days} days 23:59:59")->getTimestamp();

        $url = $this->generateUrl('cv_shared', [
            'id' => $cv->getId(),
            'expires' => $expires,
            'signature' => $this->sign($cv, $expires),
        ], UrlGeneratorInterface::ABSOLUTE_URL);

        return $this->json([
            'url' => preg_replace('#^http://(?!localhost|127\.0\.0\.1)#', 'https://', $url),
            'expiresAt' => (new \DateTimeImmutable('@' . $expires))->format(\DATE_ATOM),
        ]);
    }

    /** Lien public envoyé au recruteur : pas de connexion, mais une signature et une date limite. */
    #[Route('/shared/cv/{id}/{expires}/{signature}', name: 'cv_shared', methods: ['GET'], requirements: ['id' => '\d+', 'expires' => '\d+', 'signature' => '[a-f0-9]{64}'])]
    public function shared(int $id, int $expires, string $signature, Request $request): Response
    {
        $cv = $this->cvRepository->find($id);
        if (!$cv || $expires < time() || !hash_equals($this->sign($cv, $expires), $signature)) {
            return new Response('Ce lien de CV a expiré ou n\'est plus valable. Demandez un nouveau lien à la personne qui vous l\'a envoyé.', 410, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        return $this->serve($cv, $request->query->getBoolean('download'));
    }

    private function ownCv(int $id): ?CV
    {
        /** @var User $user */
        $user = $this->getUser();
        $cv = $this->cvRepository->find($id);

        return $cv && $cv->getUser()?->getId() === $user->getId() ? $cv : null;
    }

    /** Le nom du fichier fait partie de la signature : remplacer ou supprimer le CV invalide ses liens. */
    private function sign(CV $cv, int $expires): string
    {
        return hash_hmac('sha256', 'cv|' . $cv->getId() . '|' . $expires . '|' . $cv->getCVName(), $this->secret);
    }

    private function serve(CV $cv, bool $download): Response
    {
        $path = $this->cvDirectory . '/' . basename((string) $cv->getCVName());
        if (!$cv->getCVName() || !is_file($path)) {
            return new Response('Fichier introuvable.', 404, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $owner = $cv->getUser();
        $name = trim(($owner?->getFirstname() ?? '') . ' ' . ($owner?->getLastname() ?? '') . ' ' . ($cv->getTitle() ?? 'CV'));
        $filename = ((string) (new AsciiSlugger())->slug($name ?: 'CV')) . '.pdf';

        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', 'application/pdf');
        $response->setContentDisposition(
            $download ? ResponseHeaderBag::DISPOSITION_ATTACHMENT : ResponseHeaderBag::DISPOSITION_INLINE,
            $filename,
        );
        $response->setPrivate();
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
