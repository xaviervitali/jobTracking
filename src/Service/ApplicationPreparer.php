<?php

namespace App\Service;

use App\Entity\CV;
use App\Entity\User;
use App\Repository\CVRepository;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Prépare une candidature à partir d'une offre : description complète de l'offre,
 * CV le plus pertinent parmi ceux de l'utilisateur, et lettre de motivation.
 * Rien n'est envoyé au recruteur : l'utilisateur relit et envoie lui-même.
 */
class ApplicationPreparer
{
    /** En dessous de cette longueur, la description vient sans doute d'un extrait (Adzuna, Jooble). */
    private const SHORT_DESCRIPTION = 1500;

    private const STOP_WORDS = [
        'les', 'des', 'une', 'pour', 'avec', 'dans', 'par', 'sur', 'aux', 'est', 'sont', 'vous', 'nous', 'votre', 'notre',
        'vos', 'nos', 'qui', 'que', 'quoi', 'dont', 'plus', 'tout', 'tous', 'toute', 'toutes', 'leur', 'leurs', 'son',
        'ses', 'mais', 'ainsi', 'afin', 'entre', 'chez', 'sans', 'sous', 'etre', 'avoir', 'fait', 'faire', 'cette', 'ces',
        'cet', 'ans', 'annee', 'annees', 'mois', 'poste', 'profil', 'mission', 'missions', 'entreprise', 'equipe', 'equipes',
        'experience', 'experiences', 'recherche', 'recherchons', 'rejoindre', 'candidat', 'candidature', 'h/f', 'f/h',
        'the', 'and', 'for', 'with', 'you', 'our', 'are', 'your', 'will', 'from', 'this', 'that', 'have', 'work',
    ];

    public function __construct(
        private CVRepository $cvRepository,
        private JobUrlImporter $jobUrlImporter,
        private CoverLetterWriter $letterWriter,
        private CacheInterface $cache,
        private string $cvDirectory,
    ) {
    }

    /**
     * @return array{description: string, cv: ?array{id: int, title: string}, cvs: list<array{id: int, title: string, score: int}>, coverLetter: ?string, letterError: ?string, letterAvailable: bool, lettersRemainingToday: int}
     */
    public function prepare(User $user, string $title, string $company, string $description, ?string $url, ?int $cvId, bool $withLetter = true): array
    {
        $description = $this->completeDescription(trim($description), $url);

        $cvs = $this->cvRepository->findBy(['user' => $user]);
        $offerText = $title . ' ' . $title . ' ' . $title . ' ' . $description; // le titre compte davantage
        $ranked = [];
        foreach ($cvs as $cv) {
            $ranked[] = ['cv' => $cv, 'score' => $this->score($offerText, $this->cvText($cv))];
        }
        usort($ranked, fn ($a, $b) => $b['score'] <=> $a['score']);

        $chosen = null;
        foreach ($ranked as $entry) {
            if ($cvId === null || $entry['cv']->getId() === $cvId) {
                $chosen = $entry['cv'];
                break;
            }
        }

        $coverLetter = null;
        $letterError = null;
        // Sans clé (ni personnelle ni serveur), ou si l'utilisateur n'en veut pas, on prépare sans lettre.
        $letterAvailable = $this->letterWriter->isAvailable($user);
        if (!$withLetter || !$letterAvailable) {
            // rien à générer
        } elseif ($chosen) {
            try {
                $coverLetter = $this->letterWriter->write($user, $title, $company, $description, $this->cvText($chosen));
            } catch (CoverLetterException $e) {
                // La lettre est un plus : sans elle, le reste de la préparation reste utile.
                $letterError = $e->getMessage();
            }
        } else {
            $letterError = 'Ajoute un CV dans ton profil pour générer une lettre.';
        }

        $best = $ranked ? max(1, $ranked[0]['score']) : 1;

        return [
            'description' => $description,
            'cv' => $chosen ? ['id' => $chosen->getId(), 'title' => $chosen->getTitle()] : null,
            // Score relatif au meilleur CV (0 à 100), pour aider à choisir.
            'cvs' => array_map(fn ($e) => [
                'id' => $e['cv']->getId(),
                'title' => $e['cv']->getTitle(),
                'score' => (int) round(100 * $e['score'] / $best),
            ], $ranked),
            'coverLetter' => $coverLetter,
            'letterError' => $letterError,
            'letterAvailable' => $letterAvailable,
            'lettersRemainingToday' => $this->letterWriter->remainingToday($user),
        ];
    }

    /** Les API d'offres ne donnent souvent qu'un extrait : on tente de lire l'offre complète via son lien. */
    private function completeDescription(string $description, ?string $url): string
    {
        if (!$url || mb_strlen($description) >= self::SHORT_DESCRIPTION) {
            return $description;
        }
        try {
            $full = trim((string) ($this->jobUrlImporter->import($url)['offerDescription'] ?? ''));
            if (mb_strlen($full) > mb_strlen($description)) {
                return $full;
            }
        } catch (\Throwable) {
            // Page illisible ou protégée : on garde l'extrait.
        }

        return $description;
    }

    private function cvText(CV $cv): string
    {
        $path = $this->cvDirectory . '/' . $cv->getCVName();
        if (!$cv->getCVName() || !is_file($path)) {
            return '';
        }
        $key = 'cv_text_' . $cv->getId() . '_' . filemtime($path);

        return $this->cache->get($key, function (ItemInterface $item) use ($path) {
            $item->expiresAfter(30 * 86400);
            try {
                return $this->letterWriter->extractCvText($path);
            } catch (\Throwable) {
                return '';
            }
        });
    }

    /** Nombre de mots-clés de l'offre présents dans le CV (le titre est compté trois fois). */
    private function score(string $offerText, string $cvText): int
    {
        if ($cvText === '') {
            return 0;
        }
        $cvWords = array_flip($this->words($cvText));
        $score = 0;
        foreach (array_count_values($this->words($offerText)) as $word => $count) {
            if (isset($cvWords[$word])) {
                $score += min($count, 3);
            }
        }

        return $score;
    }

    /** @return string[] */
    private function words(string $text): array
    {
        $text = mb_strtolower($text);
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        $text = $ascii !== false ? $ascii : $text;
        preg_match_all('/[a-z0-9+#.\/]{2,}/', $text, $m);

        $stop = array_flip(self::STOP_WORDS);
        $words = [];
        foreach ($m[0] as $w) {
            $w = trim($w, './');
            // On garde les termes techniques courts (js, c#, ui…) mais pas les mots vides.
            if ($w !== '' && !isset($stop[$w]) && (strlen($w) >= 3 || preg_match('/[+#]/', $w))) {
                $words[] = $w;
            }
        }

        return $words;
    }
}
