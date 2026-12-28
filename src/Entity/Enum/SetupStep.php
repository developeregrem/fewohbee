<?php

declare(strict_types=1);

namespace App\Entity\Enum;

/**
 * A step of the setup checklist on the start page, in the order it is shown. The values are
 * stored in AppSettings::$setupSkippedSteps.
 */
enum SetupStep: string
{
    case CATEGORY = 'category';
    case ROOM = 'room';
    case PRICE = 'price';
    case ORIGIN = 'origin';
    case STATUS = 'status';
    case INVOICE_ISSUER = 'invoice_issuer';
    case INVOICE_NUMBERS = 'invoice_numbers';
    case TEMPLATES = 'templates';
    case MAIL = 'mail';
    case WORKFLOWS = 'workflows';
    case ONLINE_BOOKING = 'online_booking';

    /** Needed by everyone; the other steps are recommendations that can be skipped. */
    public function isRequired(): bool
    {
        return match ($this) {
            self::CATEGORY, self::ROOM, self::PRICE, self::ORIGIN, self::STATUS => true,
            default => false,
        };
    }
}
