<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ResetPasswordRequest;
use App\Entity\User;
use App\Service\MailService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\TerminableInterface;
use Symfony\Component\Mailer\Exception\TransportException;

final class ResetPasswordRequestTest extends WebTestCase
{
    public function testConfirmationIsIdenticalForUnknownKnownAndThrottledRequests(): void
    {
        $this->checkConfirmation(false);
    }

    public function testMailFailureKeepsTheSameConfirmation(): void
    {
        $this->checkConfirmation(true);
    }

    public function testSlowDeliveryAndTokenCreationOnlyStartAfterTheRedirectIsSent(): void
    {
        $client = static::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $em->getConnection();
        $connection->beginTransaction();

        try {
            $email = $this->createAccount($em);
            $mailer = $this->createMock(MailService::class);
            $mailer->expects(self::once())->method('sendTemplatedMail')
                ->willReturnCallback(function (): void {
                    self::assertStringContainsString('/reset-password/check-email', $this->getActualOutputForAssertion());
                    usleep(100_000);
                });
            self::getContainer()->set(MailService::class, $mailer);

            $crawler = $client->request('GET', '/reset-password/');
            $form = $crawler->filter('form[name="reset_password_request_form"]')->form();
            $form['reset_password_request_form[email]'] = $email;
            $request = Request::create($form->getUri(), 'POST', $form->getPhpValues(), server: [
                'HTTP_ORIGIN' => 'http://localhost',
            ]);
            $requests = $em->getRepository(ResetPasswordRequest::class);
            $before = $requests->count([]);
            // KernelBrowser normally runs both phases before returning to the test.
            $kernel = $client->getKernel();
            self::assertInstanceOf(TerminableInterface::class, $kernel);
            $response = $kernel->handle($request);
            self::assertTrue($response->isRedirect('/reset-password/check-email'));
            self::assertSame($before, $requests->count([]));
            $this->expectOutputString((string) $response->getContent());
            $response->sendContent();
            $kernel->terminate($request, $response);
            self::assertSame($before + 1, $requests->count([]));
        } finally {
            $connection->rollBack();
        }
    }

    private function createAccount(EntityManagerInterface $em): string
    {
        $name = 'reset_'.bin2hex(random_bytes(6));
        $email = $name.'@example.com';
        $user = (new User())
            ->setUsername($name)
            ->setPassword('synthetic-stored-hash')
            ->setFirstname('Test')
            ->setLastname('Reset')
            ->setActive(true)
            ->setEmail($email);
        $em->persist($user);
        $em->flush();

        return $email;
    }

    private function checkConfirmation(bool $failDelivery): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $em->getConnection();
        $connection->beginTransaction();

        try {
            $email = $this->createAccount($em);
            $mailer = $this->createMock(MailService::class);
            $delivery = $mailer->expects(self::once())->method('sendTemplatedMail')
                ->with($email, self::anything(), 'reset_password/email.html.twig', self::arrayHasKey('resetToken'));
            if ($failDelivery) {
                $delivery->willThrowException(new TransportException('Synthetic transport failure'));
            }
            self::getContainer()->set(MailService::class, $mailer);

            $requests = $em->getRepository(ResetPasswordRequest::class);
            $before = $requests->count([]);
            $confirmation = $this->submitRequest($client, 'unknown_'.$email);
            self::assertSame($before, $requests->count([]));
            $known = $this->submitRequest($client, $email);
            $throttled = $this->submitRequest($client, $email);
            self::assertSame($confirmation, $known);
            self::assertSame($confirmation, $throttled);
            self::assertSame($before + 1, $requests->count([]));
        } finally {
            $connection->rollBack();
        }
    }

    private function submitRequest(KernelBrowser $client, string $email): string
    {
        // A previous successful request must not mask a missing confirmation.
        $client->restart();
        $crawler = $client->request('GET', '/reset-password/');
        $form = $crawler->filter('form[name="reset_password_request_form"]')->form();
        $client->submit($form, ['reset_password_request_form[email]' => $email]);
        self::assertResponseRedirects('/reset-password/check-email', 302);
        $confirmation = $client->followRedirect();
        self::assertResponseStatusCodeSame(200);
        self::assertSelectorNotExists('input[type="email"]');
        $text = $confirmation->filter('body')->text();
        self::assertStringNotContainsString($email, $text);
        self::assertStringNotContainsString('Synthetic transport failure', $text);

        return $text;
    }
}
