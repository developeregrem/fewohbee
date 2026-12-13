<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Repository\UserRepository;
use App\Service\MailService;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

/**
 * Keep all account-dependent work after the redirect. In production PHP-FPM
 * finishes the HTTP request before Symfony dispatches kernel.terminate.
 */
final class PasswordResetSubscriber implements EventSubscriberInterface
{
    /** @var \WeakMap<RedirectResponse, array{string, string}> */
    private readonly \WeakMap $pending;

    public function __construct(
        private readonly UserRepository $users,
        private readonly ResetPasswordHelperInterface $resetPasswordHelper,
        private readonly MailService $mailer,
        private readonly TranslatorInterface $translator,
        private readonly LocaleSwitcher $localeSwitcher,
        private readonly LoggerInterface $logger,
    ) {
        $this->pending = new \WeakMap();
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::TERMINATE => 'onTerminate'];
    }

    public function defer(RedirectResponse $response, string $email, string $locale): void
    {
        // Only process the original redirect, without putting the address into the session or response.
        $this->pending[$response] = [$email, $locale];
    }

    public function onTerminate(TerminateEvent $event): void
    {
        $response = $event->getResponse();
        if (!$response instanceof RedirectResponse || !isset($this->pending[$response])) {
            return;
        }

        [$email, $locale] = $this->pending[$response];
        unset($this->pending[$response]);

        try {
            $this->localeSwitcher->runWithLocale($locale, fn () => $this->send($email));
        } catch (\Exception $exception) {
            // Transport and rendering errors can contain the address or reset link.
            $this->logger->error('Password reset email delivery failed.', ['type' => $exception::class]);
        }
    }

    private function send(string $email): void
    {
        $user = $this->users->findOneBy(['email' => $email]);
        if (null === $user) {
            return;
        }

        try {
            $resetToken = $this->resetPasswordHelper->generateResetToken($user);
        } catch (ResetPasswordExceptionInterface) {
            return;
        }

        $this->mailer->sendTemplatedMail(
            $user->getEmail(),
            $this->translator->trans('login.pwforgotten.mail.subject'),
            'reset_password/email.html.twig',
            ['resetToken' => $resetToken]
        );
    }
}
