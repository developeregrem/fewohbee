<?php

declare(strict_types=1);

namespace App\Service\Network;

use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The network boundary for web addresses that users enter or embed: iCal feeds as well as images
 * and stylesheets in PDF templates. Private, loopback and link-local destinations are refused on
 * every redirect hop, except the addresses the operator approves in ICS_FEED_ALLOWLIST.
 */
final class UserUrlNetworkGuard
{
    /**
     * @param list<string> $allowList Operator-controlled IP addresses or CIDR subnets, never user input
     *
     * @throws \InvalidArgumentException when an entry is not an IP address or CIDR subnet
     */
    public static function wrap(HttpClientInterface $httpClient, array $allowList = []): HttpClientInterface
    {
        $allowList = array_values(array_filter(array_map(trim(...), $allowList), static fn (string $entry): bool => '' !== $entry));
        foreach ($allowList as $entry) {
            [$ip, $prefix] = array_pad(explode('/', $entry, 2), 2, null);
            if (false === filter_var($ip, FILTER_VALIDATE_IP)
                || (null !== $prefix && (!ctype_digit($prefix) || (int) $prefix > (str_contains($ip, ':') ? 128 : 32)))
            ) {
                throw new \InvalidArgumentException('ICS_FEED_ALLOWLIST must contain only IP addresses or CIDR subnets.');
            }
        }

        return new NoPrivateNetworkHttpClient($httpClient, allowList: $allowList);
    }
}
