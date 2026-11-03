<?php

declare(strict_types=1);

namespace App\Entity;

enum FAQAudience: string
{
    case TRAVELER = 'TRAVELER';
    case AGENCY = 'AGENCY';
    case ALL = 'ALL';
}
