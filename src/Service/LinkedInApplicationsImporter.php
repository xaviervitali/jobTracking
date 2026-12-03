<?php

namespace App\Service;

use App\Entity\Job;
use App\Entity\JobTracking;
use App\Entity\User;
use App\Enums\ActionStatus;
use App\Repository\ActionRepository;
use App\Repository\JobRepository;
use App\Repository\JobSourceRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Importe l'historique des candidatures LinkedIn depuis l'export de données
 * (Paramètres › Confidentialité des données › Obtenir une copie de vos données).
 *
 * Accepte le fichier "Jobs/Job Applications.csv" (éventuellement découpé en
 * "Job Applications_1.csv", "_2"…) ou directement l'archive .zip de l'export.
 */
class LinkedInApplicationsImporter
{
    private const MAX_FILE_BYTES = 50 * 1024 * 1024;
    private const MAX_ROWS = 5000;

    public function __construct(
        private EntityManagerInterface $em,
        private JobRepository $jobRepository,
        private ActionRepository $actionRepository,
        private JobSourceRepository $jobSourceRepository,
    ) {
    }

    /**
     * @param UploadedFile[] $files
     * @return array{total: int, imported: int, skipped: int, errors: string[]}
     */
    public function import(User $user, array $files): array
    {
        $rows = [];
        $errors = [];

        foreach ($files as $file) {
            $name = $file->getClientOriginalName();
            if ($file->getSize() > self::MAX_FILE_BYTES) {
                $errors[] = "$name : fichier trop volumineux.";
                continue;
            }
            try {
                foreach ($this->readCsvContents($file) as $csv) {
                    array_push($rows, ...$this->parseCsv($csv));
                }
            } catch (\InvalidArgumentException $e) {
                $errors[] = "$name : " . $e->getMessage();
            }
        }

        if (!$rows && !$errors) {
            $errors[] = 'Aucune candidature trouvée dans les fichiers envoyés.';
        }

        $rows = array_slice($rows, 0, self::MAX_ROWS);

        // Déjà présentes : même offre LinkedIn (identifiant), ou candidature saisie à la main
        // (sans lien LinkedIn) pour le même poste chez le même recruteur.
        $known = [];
        foreach ($this->jobRepository->findBy(['user' => $user]) as $job) {
            $known[$this->dedupKey($job->getTitle(), $job->getRecruiter(), $job->getUrl())] = true;
        }

        $source = $this->jobSourceRepository->createQueryBuilder('s')
            ->where('LOWER(s.name) = :name')->setParameter('name', 'linkedin')
            ->setMaxResults(1)->getQuery()->getOneOrNullResult();
        $startAction = $this->actionRepository->findOneBy(['name' => ActionStatus::getStartActionName()]);

        $imported = 0;
        $skipped = 0;
        foreach ($rows as $row) {
            $key = $this->dedupKey($row['title'], $row['company'], $row['url']);
            $manualKey = $this->dedupKey($row['title'], $row['company'], null);
            if (isset($known[$key]) || isset($known[$manualKey])) {
                $skipped++;
                continue;
            }
            $known[$key] = true;

            $job = (new Job())
                ->setUser($user)
                ->setTitle(mb_substr($row['title'], 0, 255))
                ->setRecruiter(mb_substr($row['company'], 0, 255))
                ->setUrl($row['url'])
                ->setOfferDescription($row['description'])
                ->setCreatedAt($row['date'])
                ->setSource($source);
            $this->em->persist($job);

            if ($startAction) {
                $tracking = (new JobTracking())
                    ->setJob($job)
                    ->setAction($startAction)
                    ->setUser($user)
                    ->setCreatedAt($row['date']);
                $this->em->persist($tracking);
            }

            $imported++;
            if ($imported % 200 === 0) {
                $this->em->flush();
            }
        }
        $this->em->flush();

        return ['total' => count($rows), 'imported' => $imported, 'skipped' => $skipped, 'errors' => $errors];
    }

    /** @return string[] contenus CSV extraits du fichier envoyé (CSV direct ou archive d'export) */
    private function readCsvContents(UploadedFile $file): array
    {
        $path = $file->getPathname();
        $isZip = str_ends_with(strtolower($file->getClientOriginalName()), '.zip')
            || file_get_contents($path, false, null, 0, 4) === "PK\x03\x04";

        if (!$isZip) {
            return [file_get_contents($path)];
        }

        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \InvalidArgumentException('archive illisible.');
        }

        $contents = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            // On ne lit que les fichiers de candidatures, sans jamais les extraire sur disque.
            if (preg_match('#(^|/)Job Applications(_\d+)?\.csv$#i', $stat['name']) && $stat['size'] <= self::MAX_FILE_BYTES) {
                $contents[] = $zip->getFromIndex($i);
            }
        }
        $zip->close();

        if (!$contents) {
            throw new \InvalidArgumentException('aucun fichier « Job Applications.csv » dans l\'archive. As-tu bien coché « Candidatures » dans la demande d\'export ?');
        }

        return $contents;
    }

    /**
     * @return array<array{date: \DateTimeImmutable, company: string, title: string, url: ?string, description: string}>
     */
    public function parseCsv(string $csv): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv); // BOM UTF-8
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $csv);
        rewind($stream);

        $header = fgetcsv($stream, escape: '');
        if (!$header) {
            throw new \InvalidArgumentException('fichier vide.');
        }
        $columns = $this->mapColumns($header);
        if (!isset($columns['company'], $columns['title'])) {
            throw new \InvalidArgumentException('ce n\'est pas un export de candidatures LinkedIn (colonnes « Company Name » et « Job Title » introuvables).');
        }

        $rows = [];
        while (($line = fgetcsv($stream, escape: '')) !== false) {
            $get = fn (string $col) => isset($columns[$col]) ? trim((string) ($line[$columns[$col]] ?? '')) : '';
            $company = $get('company');
            $title = $get('title');
            if ($company === '' && $title === '') {
                continue;
            }

            $description = 'Candidature importée depuis l\'export LinkedIn.';
            if (($qa = $get('questions')) !== '') {
                $description .= "\n\nQuestions posées lors de la candidature :\n" . str_replace(' | ', "\n", $qa);
            }
            if (($resume = $get('resume')) !== '') {
                $description .= "\n\nCV envoyé : " . $resume;
            }

            $rows[] = [
                'date' => $this->parseDate($get('date')),
                'company' => $company !== '' ? $company : 'Entreprise inconnue',
                'title' => $title !== '' ? $title : 'Poste inconnu',
                'url' => $this->normalizeJobUrl($get('url')),
                'description' => $description,
            ];
        }
        fclose($stream);

        return $rows;
    }

    /** @return array<string, int> nom logique => index de colonne */
    private function mapColumns(array $header): array
    {
        $patterns = [
            'date' => '/application date|date de candidature|applied/',
            'company' => '/company|entreprise/',
            'title' => '/job title|title|intitul|poste/',
            'url' => '/url|lien/',
            'resume' => '/resume|cv/',
            'questions' => '/question/',
        ];
        $columns = [];
        foreach ($header as $index => $name) {
            $name = strtolower(trim((string) $name));
            foreach ($patterns as $key => $pattern) {
                if (!isset($columns[$key]) && preg_match($pattern, $name)) {
                    $columns[$key] = $index;
                    break;
                }
            }
        }

        return $columns;
    }

    private function parseDate(string $value): \DateTimeImmutable
    {
        // LinkedIn exporte au format américain : "8/14/24, 10:23 AM".
        foreach (['n/j/y, g:i A', 'n/j/Y, g:i A', 'n/j/y, H:i', 'n/j/y', 'Y-m-d H:i:s', 'Y-m-d', 'd/m/Y H:i', 'd/m/Y'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $value);
            if ($date !== false && !\DateTimeImmutable::getLastErrors()) {
                return $date;
            }
        }
        try {
            return new \DateTimeImmutable($value !== '' ? $value : 'now');
        } catch (\Exception) {
            return new \DateTimeImmutable();
        }
    }

    private function normalizeJobUrl(string $url): ?string
    {
        if ($url === '') {
            return null;
        }
        if (preg_match('#linkedin\.com/(?:comm/)?jobs/view/(?:[^/?]*-)?(\d+)#', $url, $m)) {
            return 'https://www.linkedin.com/jobs/view/' . $m[1] . '/';
        }

        return preg_match('#^https?://#i', $url) ? mb_substr($url, 0, 255) : null;
    }

    /** Identifiant de l'offre LinkedIn si on l'a, sinon "intitulé@recruteur" normalisés. */
    private function dedupKey(?string $title, ?string $company, ?string $url): string
    {
        if ($url && preg_match('#linkedin\.com/jobs/view/(\d+)#', $url, $m)) {
            return 'li:' . $m[1];
        }
        $norm = fn (?string $s) => preg_replace('/[^a-z0-9]+/', '', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string) $s) ?: ''));

        return 'job:' . $norm($title) . '@' . $norm($company);
    }
}
