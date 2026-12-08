<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use App\Repository\AgendaEventRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/** Rendez-vous de l'agenda (entretien, relance, salon…), lié ou non à une candidature. */
#[ORM\Entity(repositoryClass: AgendaEventRepository::class)]
#[ORM\Index(columns: ['start_at'], name: 'idx_agenda_event_start')]
#[ApiResource(
    normalizationContext: ['groups' => ['event:read']],
    denormalizationContext: ['groups' => ['event:write']],
    security: "is_granted('ROLE_USER')",
    order: ['startAt' => 'ASC'],
    paginationItemsPerPage: 200,
    operations: [
        new GetCollection(),
        new Get(security: "is_granted('ROLE_USER') and object.getUser() == user"),
        new Post(),
        new Patch(security: "is_granted('ROLE_USER') and object.getUser() == user"),
        new Delete(security: "is_granted('ROLE_USER') and object.getUser() == user"),
    ]
)]
class AgendaEvent
{
    public const TYPES = ['entretien', 'relance', 'rdv', 'autre'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['event:read'])]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?User $user = null;

    /** Candidature liée (facultative) ; si elle est supprimée, le rendez-vous reste. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    #[Groups(['event:read', 'event:write'])]
    private ?Job $job = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[Groups(['event:read', 'event:write'])]
    private ?string $title = null;

    #[ORM\Column(length: 30, nullable: true)]
    #[Assert\Choice(choices: self::TYPES)]
    #[Groups(['event:read', 'event:write'])]
    private ?string $type = 'rdv';

    #[ORM\Column]
    #[Assert\NotNull]
    #[Groups(['event:read', 'event:write'])]
    private ?\DateTimeImmutable $startAt = null;

    #[ORM\Column(nullable: true)]
    #[Assert\Expression('this.getEndAt() === null or this.getEndAt() >= this.getStartAt()', message: 'La fin doit être après le début.')]
    #[Groups(['event:read', 'event:write'])]
    private ?\DateTimeImmutable $endAt = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    #[Groups(['event:read', 'event:write'])]
    private ?string $location = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Groups(['event:read', 'event:write'])]
    private ?string $description = null;

    #[ORM\Column]
    #[Groups(['event:read'])]
    private ?\DateTimeImmutable $createdAt = null;

    public function getId(): ?int { return $this->id; }

    public function getUser(): ?User { return $this->user; }
    public function setUser(?User $user): static { $this->user = $user; return $this; }

    public function getJob(): ?Job { return $this->job; }
    public function setJob(?Job $job): static { $this->job = $job; return $this; }

    public function getTitle(): ?string { return $this->title; }
    public function setTitle(string $title): static { $this->title = $title; return $this; }

    public function getType(): ?string { return $this->type; }
    public function setType(?string $type): static { $this->type = $type; return $this; }

    public function getStartAt(): ?\DateTimeImmutable { return $this->startAt; }
    // Les dates sont ramenées au fuseau du serveur : la base ne garde pas le décalage horaire.
    public function setStartAt(\DateTimeImmutable $startAt): static { $this->startAt = self::local($startAt); return $this; }

    public function getEndAt(): ?\DateTimeImmutable { return $this->endAt; }
    public function setEndAt(?\DateTimeImmutable $endAt): static { $this->endAt = $endAt ? self::local($endAt) : null; return $this; }

    private static function local(\DateTimeImmutable $date): \DateTimeImmutable
    {
        return $date->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    public function getLocation(): ?string { return $this->location; }
    public function setLocation(?string $location): static { $this->location = $location; return $this; }

    public function getDescription(): ?string { return $this->description; }
    public function setDescription(?string $description): static { $this->description = $description; return $this; }

    public function getCreatedAt(): ?\DateTimeImmutable { return $this->createdAt; }
    public function setCreatedAt(\DateTimeImmutable $createdAt): static { $this->createdAt = $createdAt; return $this; }
}
