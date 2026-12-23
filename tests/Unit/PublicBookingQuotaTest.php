<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Exception\PublicBookingException;
use App\Exception\PublicBookingQuotaExceeded;
use App\Security\AbuseWindow;
use App\Service\OnlineBooking\PublicBookingQuota;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Checks that booking quotas are opt-in and count one successful submission
 * per IP and normalized email, even when several rooms are booked together.
 */
final class PublicBookingQuotaTest extends TestCase
{
    public function testBusyLockStopsBookingWithATemporaryError(): void
    {
        $db = $this->createStub(Connection::class);
        $db->method('fetchOne')->willReturn(0);
        $quota = new PublicBookingQuota(new AbuseWindow(new ArrayAdapter(), $db, 'test'), true);
        $this->expectException(\App\Exception\BookingProtectionUnavailable::class);
        $quota->submit('192.0.2.1', 'guest@example.org', static fn () => self::fail('Booking must not be created'));
    }

    public function testClientNetworkHandlesMappedAddressesAndSeparatePrefixes(): void
    {
        self::assertSame('192.0.2.1', \App\Security\ClientNetwork::address('::ffff:c000:201'));
        self::assertSame('2001:db8:0:1::', \App\Security\ClientNetwork::address('2001:db8:0:1::a'));
        self::assertSame('2001:db8::', \App\Security\ClientNetwork::address('2001:db8::b'));
    }

    public function testDefaultDoesNotReadOrWriteCounters(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('fetchOne');
        $quota = new PublicBookingQuota(new AbuseWindow(new ArrayAdapter(), $db, 'test'), false);
        for ($i = 0; $i < 9; ++$i) {
            self::assertTrue($quota->submit('192.0.2.1', 'guest@example.org', static fn () => true));
        }
    }

    public function testOnlySuccessfulSubmissionsConsumeIpAndNormalizedEmailBudget(): void
    {
        $db = $this->createStub(Connection::class);
        $db->method('fetchOne')->willReturn(1);
        $quota = new PublicBookingQuota(new AbuseWindow(new ArrayAdapter(), $db, 'test'), true);
        $email = 'guest@example.org';
        $ip = '2001:db8::1';
        try {
            $quota->submit($ip, $email, static fn () => throw new PublicBookingException('invalid'));
        } catch (PublicBookingException $e) {
            self::assertSame('invalid', $e->getMessage());
        }
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(2, $quota->submit($ip, $email, static fn () => 2));
        }
        foreach ([['2001:db8::b', 'other@example.org'], ['192.0.2.1', ' GUEST@example.org ']] as [$address, $mail]) {
            try {
                $quota->submit($address, $mail, static fn () => self::fail('Blocked booking reached persistence'));
            } catch (PublicBookingQuotaExceeded $e) {
                self::assertGreaterThan(0, $e->retryAfter);
            }
        }
    }
}
