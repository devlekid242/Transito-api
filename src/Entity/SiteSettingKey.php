<?php

declare(strict_types=1);

namespace App\Entity;

enum SiteSettingKey: string
{
    case CONTACT_PHONE = 'contact_phone';
    case CONTACT_WHATSAPP = 'contact_whatsapp';
    case CONTACT_EMAIL = 'contact_email';
    case OFFICE_ADDRESS = 'office_address';
    case OFFICE_HOURS = 'office_hours';
    case APPSTORE_URL = 'appstore_url';
    case PLAYSTORE_URL = 'playstore_url';
    case SOCIAL_FACEBOOK = 'social_facebook';
    case SOCIAL_INSTAGRAM = 'social_instagram';
    case SOCIAL_X = 'social_x';
    case SOCIAL_LINKEDIN = 'social_linkedin';
    case TERMS_URL = 'terms_url';
}
