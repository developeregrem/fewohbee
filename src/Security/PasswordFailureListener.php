<?php

declare(strict_types=1);

namespace App\Security;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Http\Authenticator\FormLoginAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

/**
 * Extends form login throttling when EXTENDED_ABUSE_PROTECTION is enabled.
 *
 * Checks the client IP budget before hashing a password and records rejected
 * credentials in the installation's rolling windows. Each confirmed failure
 * emits a network-only event. Attempts during a long throttle are logged
 * separately so operators can distinguish persistent retries. CSRF rejections,
 * policy refusals and throttled requests do not consume this budget.
 */
final class PasswordFailureListener
{
    public function __construct(
        private readonly RequestStack $requests,
        private readonly AbuseWindow $window,
        #[Autowire(service: 'monolog.logger.abuse')]
        private readonly LoggerInterface $logger,
        #[Autowire('%env(bool:EXTENDED_ABUSE_PROTECTION)%')]
        private readonly bool $enabled,
    ) {
    }

    // After CSRF and password policy, before user lookup and password hashing.
    #[AsEventListener(priority: 384)]
    public function check(CheckPassportEvent $event): void
    {
        $request = $this->requests->getCurrentRequest();
        $credentials = $event->getPassport()->getBadge(PasswordCredentials::class);
        if (!$this->enabled || !$event->getAuthenticator() instanceof FormLoginAuthenticator
            || !$credentials instanceof PasswordCredentials || '' === $credentials->getPassword()
            || null === ($ip = $request?->getClientIp())) {
            return;
        }

        $key = $this->window->key('login', ClientNetwork::address($ip));
        $delay = $this->delay($key);
        if ($delay > 0) {
            throw new TooManyLoginAttemptsAuthenticationException((int) ceil($delay / 60));
        }
        $request->attributes->set('_password_check', $key);
    }

    /** The short throttle alone must never trigger a network-wide ban. */
    private function delay(string $key): int
    {
        try {
            $events = $this->window->recent($key, 3600);
        } catch (\Exception $e) {
            $this->logger->warning('abuse_store_unavailable', ['operation' => 'login_read', 'error' => $e::class]);

            return 0;
        }
        $now = time();
        $limits = [3600 => 20, 900 => 10];
        foreach ($limits as $seconds => $limit) {
            $recent = array_filter($events, static fn (int $at): bool => $at > $now - $seconds);
            if (count($recent) >= $limit) {
                return min($recent) + $seconds - $now;
            }
        }

        return 0;
    }

    #[AsEventListener]
    public function failed(LoginFailureEvent $event): void
    {
        $request = $event->getRequest();
        if (!$this->enabled || !$event->getAuthenticator() instanceof FormLoginAuthenticator
            || null === ($ip = $request->getClientIp())) {
            return;
        }

        $network = ClientNetwork::address($ip);
        $error = $event->getException();
        if ($error instanceof TooManyLoginAttemptsAuthenticationException) {
            // Symfony can reject the request before our CheckPassport listener.
            if ($this->delay($this->window->key('login', $network)) > 0) {
                $this->logger->notice('password_throttled', ['ip' => $network]);
            }

            return;
        }

        $key = $request->attributes->get('_password_check');
        if (!is_string($key)
            || !in_array($error::class, [BadCredentialsException::class, UserNotFoundException::class], true)
            || (null !== $error->getPrevious() && !$error->getPrevious() instanceof UserNotFoundException)) {
            return;
        }

        try {
            $this->window->synchronized($key, function () use ($key): void {
                $events = $this->window->recent($key, 3600);
                $events[bin2hex(random_bytes(12))] = time();
                $this->window->save($key, array_slice($events, -20, null, true), 3600);
            });
        } catch (\Exception $e) {
            $this->logger->warning('abuse_store_unavailable', ['operation' => 'login_write', 'error' => $e::class]);
        }
        $this->logger->notice('password_failure', ['ip' => $network]);
    }
}
