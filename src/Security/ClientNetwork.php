<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Groups client addresses for abuse counters without changing the request IP.
 * Native IPv6 privacy addresses share a /64. IPv4 and IPv4-mapped addresses
 * use the same individual IPv4 key. Geolocation still sees the original IP.
 */
final class ClientNetwork
{
    public static function address(string $ip): string
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return $ip;
        }

        $bytes = inet_pton($ip);
        if (false === $bytes) {
            return $ip;
        }
        if (str_starts_with($bytes, str_repeat("\0", 10)."\xff\xff")) {
            return inet_ntop(substr($bytes, 12)) ?: $ip;
        }

        return inet_ntop(substr($bytes, 0, 8).str_repeat("\0", 8)) ?: $ip;
    }
}
