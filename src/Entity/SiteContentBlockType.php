<?php

declare(strict_types=1);

namespace App\Entity;

enum SiteContentBlockType: string
{
    case HERO = 'HERO';
    case TEXT = 'TEXT';
    case STEPS = 'STEPS';
    case CTA = 'CTA';
    case LINK_LIST = 'LINK_LIST';
    case FEATURES = 'FEATURES';
    case IMAGE = 'IMAGE';
}
