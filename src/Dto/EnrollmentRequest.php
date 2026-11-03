<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final class EnrollmentRequest
{
    public function __construct(
        #[Assert\NotBlank(message: 'Le nom de l’agence est obligatoire.')]
        #[Assert\Length(max: 100, maxMessage: 'Le nom de l’agence ne peut pas dépasser {{ limit }} caractères.')]
        public string $agencyName,
        #[Assert\NotBlank(message: 'Le représentant légal est obligatoire.')]
        #[Assert\Length(max: 100, maxMessage: 'Le représentant légal ne peut pas dépasser {{ limit }} caractères.')]
        public string $legalRepresentative,
        #[Assert\NotBlank(message: 'L’adresse e-mail est obligatoire.')]
        #[Assert\Email(mode: 'strict', message: 'L’adresse e-mail n’est pas valide.')]
        #[Assert\Length(max: 180, maxMessage: 'L’adresse e-mail ne peut pas dépasser {{ limit }} caractères.')]
        public string $email,
        #[Assert\NotBlank(message: 'Le téléphone est obligatoire.')]
        #[Assert\Length(max: 20, maxMessage: 'Le téléphone ne peut pas dépasser {{ limit }} caractères.')]
        #[Assert\Regex(pattern: '/^[\+]?[0-9\s\-\()]+$/', message: 'Le numéro de téléphone n’est pas valide.')]
        public string $phone,
        #[Assert\NotBlank(message: 'La ville est obligatoire.')]
        #[Assert\Length(max: 50, maxMessage: 'La ville ne peut pas dépasser {{ limit }} caractères.')]
        public string $city,
        #[Assert\Positive(message: 'La taille de la flotte doit être supérieure ou égale à 1.')]
        public int $fleetSize,
        #[Assert\Count(min: 1, max: 10, minMessage: 'Indiquez au moins une ligne prévue.', maxMessage: 'Vous ne pouvez pas indiquer plus de {{ limit }} lignes prévues.')]
        #[Assert\All([
            new Assert\Length(
                min: 2,
                max: 80,
                minMessage: 'Chaque ligne prévue doit contenir au moins {{ limit }} caractères.',
                maxMessage: 'Chaque ligne prévue ne peut pas dépasser {{ limit }} caractères.',
            ),
        ])]
        public array $routesPlanned,
        #[Assert\NotBlank(message: 'La description est obligatoire.')]
        #[Assert\Length(
            min: 50,
            max: 2000,
            minMessage: 'La description doit contenir au moins {{ limit }} caractères.',
            maxMessage: 'La description ne peut pas dépasser {{ limit }} caractères.',
        )]
        public string $description,
        public string $website = '',
    ) {}
}
