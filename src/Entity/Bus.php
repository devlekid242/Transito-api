<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Delete;

use App\Controller\BusController;
use App\Repository\BusRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: BusRepository::class)]
#[ORM\Table(name: '`buses`')]
#[ApiResource(
    normalizationContext: ['groups' => ['bus:read']],
    denormalizationContext: ['groups' => ['bus:write']],
    operations: [

        new GetCollection(
            uriTemplate: '/buses/maintenance-schedule',
            controller: BusController::class . '::maintenanceSchedule',
            name: 'api_buses_maintenance_schedule',
            read: false
        ),
        new GetCollection(
            uriTemplate: '/buses/agency',
            controller: BusController::class . '::getAgencyBus',
            name: 'api_buses_by_agency',
            read: false,
            security: "is_granted('AGENCY_ADMIN_ACCESS')"
        ),
        new GetCollection(
            uriTemplate: '/buses',
            controller: BusController::class . '::getAgencyBus',
            name: 'api_buses_list',
            read: false,
            security: "is_granted('AGENCY_ADMIN_ACCESS')"
        ),
        new Get(
            uriTemplate: '/buses/{id}',
            controller: BusController::class . '::getAgencyBusById',
            name: 'api_buses_detail',
            read: false,
            security: "is_granted('AGENCY_ADMIN_ACCESS')"
        ),
        new Post(
            uriTemplate: '/buses',
            controller: BusController::class . '::createBus',
            name: 'api_buses_create',
            read: false,
            security: "is_granted('AGENCY_ADMIN_ACCESS')"
        ),
        new Put(
            uriTemplate: '/buses/{id}',
            controller: BusController::class . '::updateBus',
            name: 'api_buses_update',
            read: false,
            security: "is_granted('AGENCY_ADMIN_ACCESS')"
        ),
        new Delete(
            uriTemplate: '/buses/{id}',
            controller: BusController::class . '::deleteBus',
            name: 'api_buses_delete',
            read: false,
            security: "is_granted('AGENCY_ADMIN_ACCESS')"
        )
    ]
)]
class Bus
{
    /**
     * Dispositions possibles : « sièges à gauche de l'allée + sièges à droite ».
     * 2+1 : bus VIP | 2+2 : standard | 3+1 : coaster | 3+2 : grand modèle (ex. Yutong 55 places)
     */
    public const SEAT_LAYOUTS = ['2+1', '2+2', '3+1', '3+2'];

    /** Équipements proposés à bord (clés stables, les libellés sont gérés côté interface). */
    public const AMENITIES = [
        'wifi',
        'climatisation',
        'ventilation',
        'toilettes',
        'television',
        'prises_usb',
        'sieges_inclinables',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['bus:read', 'trip:read'])]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Agency::class)]
    #[ORM\JoinColumn(name: 'agency_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull(message: "L'agence d'appartenance est obligatoire.")]
    #[Groups(['bus:read', 'bus:write'])]
    private ?Agency $agency = null;

    #[ORM\Column(name: 'registration_number', length: 30, unique: true)]
    #[Assert\NotBlank(message: "Le numéro d'immatriculation est obligatoire.")]
    #[Groups(['bus:read', 'bus:write', 'trip:read'])]
    private ?string $registrationNumber = null;

    #[ORM\Column]
    #[Assert\NotNull(message: "La capacité d'assise du bus est obligatoire.")]
    #[Assert\Positive(message: "La capacité doit être supérieure à zéro.")]
    #[Groups(['bus:read', 'bus:write', 'trip:read'])]
    private ?int $capacity = null;

    #[ORM\Column(length: 30, options: ['default' => 'Classique'])]
    #[Assert\Choice(choices: ['VIP', 'Classique'], message: "La catégorie de bus choisie est invalide.")]
    #[Groups(['bus:read', 'bus:write', 'trip:read'])]
    private string $category = 'Classique';

    #[ORM\Column(name: 'seat_layout', length: 10, options: ['default' => '2+2'])]
    #[Assert\Choice(choices: self::SEAT_LAYOUTS, message: "La disposition des sièges est invalide.")]
    #[Groups(['bus:read', 'bus:write', 'trip:read'])]
    private string $seatLayout = '2+2';

    /** @var string[] */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    #[Assert\All([new Assert\Choice(choices: self::AMENITIES, message: "Équipement inconnu : {{ value }}.")])]
    #[Groups(['bus:read', 'bus:write', 'trip:read'])]
    private array $amenities = [];

    #[ORM\Column(length: 30, options: ['default' => 'disponible'])]
    #[Assert\Choice(choices: ['disponible', 'maintenance', 'hors_service'], message: "Le statut du bus est invalide.")]
    #[Groups(['bus:read', 'bus:write'])]
    private string $status = 'disponible';

    #[ORM\Column(length: 100, nullable: true)]
    #[Groups(['bus:read', 'bus:write', 'trip:read'])]
    private ?string $brand = null;

    #[ORM\Column(length: 100, nullable: true)]
    #[Groups(['bus:read', 'bus:write', 'trip:read'])]
    private ?string $model = null;

    #[ORM\Column(length: 50, nullable: true)]
    #[Groups(['bus:read', 'bus:write'])]
    private ?string $color = null;

    #[ORM\Column(name: 'acquisition_date', type: Types::DATE_MUTABLE, nullable: true)]
    #[Groups(['bus:read', 'bus:write'])]
    private ?\DateTimeInterface $acquisitionDate = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['bus:read', 'bus:write'])]
    private ?int $mileage = null;

    #[ORM\Column(name: 'last_maintenance_date', type: Types::DATE_MUTABLE, nullable: true)]
    #[Groups(['bus:read', 'bus:write'])]
    private ?\DateTimeInterface $lastMaintenanceDate = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_MUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
    #[Groups(['bus:read'])]
    private ?\DateTimeInterface $createdAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAgency(): ?Agency
    {
        return $this->agency;
    }

    public function setAgency(?Agency $agency): static
    {
        $this->agency = $agency;
        return $this;
    }

    public function getRegistrationNumber(): ?string
    {
        return $this->registrationNumber;
    }

    public function setRegistrationNumber(string $registrationNumber): static
    {
        $this->registrationNumber = $registrationNumber;
        return $this;
    }

    public function getCapacity(): ?int
    {
        return $this->capacity;
    }

    public function setCapacity(int $capacity): static
    {
        $this->capacity = $capacity;
        return $this;
    }

    public function getCategory(): string
    {
        return $this->category;
    }

    public function setCategory(string $category): static
    {
        $this->category = $category;
        return $this;
    }

    public function getSeatLayout(): string
    {
        return $this->seatLayout;
    }

    public function setSeatLayout(string $seatLayout): static
    {
        $this->seatLayout = in_array($seatLayout, self::SEAT_LAYOUTS, true) ? $seatLayout : '2+2';
        return $this;
    }

    /** @return string[] */
    public function getAmenities(): array
    {
        return $this->amenities;
    }

    /** @param string[] $amenities */
    public function setAmenities(array $amenities): static
    {
        // Ne garde que les équipements connus, sans doublon, dans l'ordre de la liste de référence.
        $this->amenities = array_values(array_intersect(self::AMENITIES, $amenities));
        return $this;
    }

    /** @return int[] [places à gauche de l'allée, places à droite] */
    private function getSeatColumns(): array
    {
        [$left, $right] = array_map('intval', explode('+', $this->seatLayout));
        return [$left, $right];
    }

    /**
     * Plan du bus pour les applications.
     * Numérotation par colonne, dans le sens de la longueur : la colonne A va de l'avant
     * à l'arrière (A1, A2…), puis la colonne B, etc. Les places sont numérotées 1..capacité
     * dans cet ordre (A1 = 1, A2 = 2…, B1 = rangées + 1…).
     *
     * @return array{layout:string,leftColumns:int,rightColumns:int,rows:int,columns:string[],numbering:string}
     */
    #[Groups(['bus:read', 'trip:read'])]
    public function getSeatMap(): array
    {
        [$left, $right] = $this->getSeatColumns();
        $perRow = $left + $right;
        $capacity = max(0, (int) $this->capacity);

        return [
            'layout' => $this->seatLayout,
            'leftColumns' => $left,
            'rightColumns' => $right,
            'rows' => $capacity > 0 ? (int) ceil($capacity / $perRow) : 0,
            'columns' => array_map(static fn (int $i): string => chr(65 + $i), range(0, $perRow - 1)),
            'numbering' => 'column',
        ];
    }

    /** Étiquette d'une place (ex. 14 → « B3 » sur un bus de 11 rangées). */
    public function getSeatLabel(int $seatNumber): string
    {
        $rows = max(1, $this->getSeatMap()['rows']);
        $index = max(0, $seatNumber - 1);

        return chr(65 + intdiv($index, $rows)) . (($index % $rows) + 1);
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;
        return $this;
    }

    public function getBrand(): ?string
    {
        return $this->brand;
    }

    public function setBrand(?string $brand): static
    {
        $this->brand = $brand;
        return $this;
    }

    public function getModel(): ?string
    {
        return $this->model;
    }

    public function setModel(?string $model): static
    {
        $this->model = $model;
        return $this;
    }

    public function getColor(): ?string
    {
        return $this->color;
    }

    public function setColor(?string $color): static
    {
        $this->color = $color;
        return $this;
    }

    public function getAcquisitionDate(): ?\DateTimeInterface
    {
        return $this->acquisitionDate;
    }

    public function setAcquisitionDate(?\DateTimeInterface $acquisitionDate): static
    {
        $this->acquisitionDate = $acquisitionDate;
        return $this;
    }

    public function getMileage(): ?int
    {
        return $this->mileage;
    }

    public function setMileage(?int $mileage): static
    {
        $this->mileage = $mileage;
        return $this;
    }

    public function getLastMaintenanceDate(): ?\DateTimeInterface
    {
        return $this->lastMaintenanceDate;
    }

    public function setLastMaintenanceDate(?\DateTimeInterface $lastMaintenanceDate): static
    {
        $this->lastMaintenanceDate = $lastMaintenanceDate;
        return $this;
    }

    public function getCreatedAt(): ?\DateTimeInterface
    {
        return $this->createdAt;
    }
}