<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Security\AbuseWindow;
use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Exercises the real login firewall with extended protection on and off.
 * Only rejected credentials should leave a counter entry, never invalid CSRF.
 */
#[BackupGlobals(true)]
final class ExtendedAbuseProtectionTest extends WebTestCase
{
    /** @return iterable<array{bool}> */
    public static function settings(): iterable
    {
        yield [true];
        yield [false];
    }

    #[DataProvider('settings')]
    public function testOnlyCheckedPasswordsAreRecordedWhenEnabled(bool $enabled): void
    {
        $_SERVER['EXTENDED_ABUSE_PROTECTION'] = $_ENV['EXTENDED_ABUSE_PROTECTION'] = $enabled ? 'true' : 'false';
        $client = self::createClient();
        $client->disableReboot();
        $ip = '2001:db8:'.bin2hex(random_bytes(2)).':'.bin2hex(random_bytes(2)).'::1';
        $client->setServerParameter('REMOTE_ADDR', $ip);
        $window = self::getContainer()->get(AbuseWindow::class);
        $key = $window->key('login', \App\Security\ClientNetwork::address($ip));
        $handler = new \Monolog\Handler\TestHandler();
        $logger = self::getContainer()->get('monolog.logger.abuse');
        self::assertInstanceOf(\Monolog\Logger::class, $logger);
        $logger->pushHandler($handler);
        $crawler = $client->request('GET', '/login');
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');
        $data = ['_username' => 'test-admin', '_password' => 'wrong'];
        $client->request('POST', '/login', $data + ['_csrf_token' => 'invalid']);
        self::assertCount(0, $window->recent($key, 3600));
        $client->request('POST', '/login', $data + ['_csrf_token' => $token], [], ['HTTP_REFERER' => 'http://localhost/login']);
        self::assertCount($enabled ? 1 : 0, $window->recent($key, 3600));
        self::assertSame($enabled, $handler->hasNotice('password_failure'));

        $window->save($key, array_fill_keys(range('a', 'j'), time() - 120), 3600);
        $client->setServerParameter('REMOTE_ADDR', substr($ip, 0, -1).'2');
        $client->request('POST', '/login', $data + ['_csrf_token' => $token], [], ['HTTP_REFERER' => 'http://localhost/login']);
        self::assertSame($enabled, $handler->hasNotice('password_throttled'));
    }
}
