<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\MailCorrespondence;
use App\Entity\Reservation;
use App\Entity\Role;
use App\Entity\Template;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The text of a sent e-mail is HTML that staff or, through templates, guests wrote. Whoever reads
 * the mail later gets it only as the document of a sandbox without scripts and without the app's
 * origin, never as markup of the page.
 */
final class CorrespondenceShowMailTest extends WebTestCase
{
    private const string TEXT = '<p>Hello</p><img src=x onerror="alert(1)"><script>alert(2)</script>';

    public function testTheTextOfASentMailIsOnlyShownInsideTheSandbox(): void
    {
        $client = self::createClient();
        $admin = $this->createUser(['ROLE_ADMIN']);
        $mail = $this->createMail();
        $client->loginUser($admin);

        try {
            $crawler = $client->request('POST', sprintf('/correspondence/show/%d', $mail->getId()), [
                'reservationId' => (string) $mail->getReservation()?->getId(),
            ]);

            self::assertResponseIsSuccessful();
            $html = (string) $client->getResponse()->getContent();
            self::assertStringNotContainsString('<img src=x', $html);
            self::assertStringNotContainsString('<script>', $html);
            self::assertCount(0, $crawler->filter('[onerror], script'));

            $frame = $crawler->filter('iframe.correspondence-mail-frame');
            self::assertCount(1, $frame);
            self::assertSame('allow-popups allow-popups-to-escape-sandbox', $frame->attr('sandbox'));
            self::assertStringContainsString('<body>'.self::TEXT.'</body>', (string) $frame->attr('srcdoc'));
        } finally {
            $this->remove($mail, $admin);
        }
    }

    private function createMail(): MailCorrespondence
    {
        $reservation = $this->em()->getRepository(Reservation::class)->findOneBy([], ['id' => 'ASC'])
            ?? throw new \RuntimeException('Sample data must contain a reservation.');
        $template = $this->em()->getRepository(Template::class)->findOneBy([])
            ?? throw new \RuntimeException('Sample data must contain a template.');
        $mail = (new MailCorrespondence())
            ->setName('Sandboxed mail')
            ->setRecipient('guest@example.com')
            ->setSubject('Sandboxed mail')
            ->setText(self::TEXT)
            ->setTemplate($template)
            ->setReservation($reservation);
        $this->em()->persist($mail);
        $this->em()->flush();

        return $mail;
    }

    /** @param list<string> $roles */
    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername('showmail_'.bin2hex(random_bytes(6)));
        $user->setFirstname('Test');
        $user->setLastname('Show mail');
        $user->setEmail(sprintf('showmail+%s@example.com', bin2hex(random_bytes(4))));
        $user->setActive(true);
        $user->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, 'ChangeMe123!'));
        $user->setLastSeenVersion('99.99.99');
        $user->setRoleEntities(array_values(array_filter(array_map(
            fn (string $name): ?Role => $this->em()->getRepository(Role::class)->findOneBy(['role' => $name]),
            $roles,
        ))));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function remove(MailCorrespondence $mail, User $user): void
    {
        foreach ([$this->em()->find(MailCorrespondence::class, $mail->getId()), $this->em()->find(User::class, $user->getId())] as $entity) {
            if (null !== $entity) {
                $this->em()->remove($entity);
            }
        }
        $this->em()->flush();
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
