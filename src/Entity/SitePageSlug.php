<?php

declare(strict_types=1);

namespace App\Entity;

enum SitePageSlug: string
{
    case HOME = 'home';
    case AGENCES = 'agences';
    case CONTACT = 'contact';
    case CONFIDENTIALITE = 'confidentialite';
}
