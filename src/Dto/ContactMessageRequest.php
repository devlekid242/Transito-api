<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final class ContactMessageRequest
{
    public function __construct(
        #[Assert\NotBlank(message: 'Le nom est obligatoire.')]
        #[Assert\Length(min: 2, max: 100, minMessage: 'Le nom doit contenir au moins {{ limit }} caractères.', maxMessage: 'Le nom ne peut pas dépasser {{ limit }} caractères.')]
        public string $name = '',
        #[Assert\NotBlank(message: 'L’adresse e-mail est obligatoire.')]
        #[Assert\Email(message: 'L’adresse e-mail n’est pas valide.')]
        #[Assert\Length(max: 180, maxMessage: 'L’adresse e-mail ne peut pas dépasser {{ limit }} caractères.')]
        public string $email = '',
        #[Assert\NotBlank(message: 'Le sujet est obligatoire.')]
        #[Assert\Length(min: 3, max: 150, minMessage: 'Le sujet doit contenir au moins {{ limit }} caractères.', maxMessage: 'Le sujet ne peut pas dépasser {{ limit }} caractères.')]
        #[Assert\Regex(pattern: '/^[^\r\n]*\z/', message: 'Le sujet ne peut pas contenir de retour à la ligne.')]
        public string $subject = '',
        #[Assert\NotBlank(message: 'Le message est obligatoire.')]
        #[Assert\Length(min: 10, max: 3000, minMessage: 'Le message doit contenir au moins {{ limit }} caractères.', maxMessage: 'Le message ne peut pas dépasser {{ limit }} caractères.')]
        public string $message = '',
        public string $website = '',
    ) {}
}
