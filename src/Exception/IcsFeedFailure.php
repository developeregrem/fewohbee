<?php

declare(strict_types=1);

namespace App\Exception;

/** Identifies the externally meaningful reason an ICS feed could not be loaded or read. */
enum IcsFeedFailure: string
{
    case HttpStatus = 'http_status';
    case Redirect = 'redirect';
    case Unreachable = 'unreachable';
    case TooLarge = 'too_large';
    case TooComplex = 'too_complex';
}
