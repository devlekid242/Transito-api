<?php

declare(strict_types=1);

namespace App\Entity;

enum SitePublicationStatus: string
{
    case DRAFT = 'DRAFT';
    case PUBLISHED = 'PUBLISHED';
}
