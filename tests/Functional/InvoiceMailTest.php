<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Appartment;
use App\Entity\Customer;
use App\Entity\CustomerAddresses;
use App\Entity\FileCorrespondence;
use App\Entity\Invoice;
use App\Entity\MailCorrespondence;
use App\Entity\Reservation;
use App\Entity\ReservationOrigin;
use App\Entity\ReservationStatus;
use App\Entity\Role;
use App\Entity\Template;
use App\Entity\TemplateType;
use App\Entity\User;
use App\Entity\Workflow;
use App\Service\TemplatesService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

/**
 * Sending invoices from the mail editor: from the conversations of a reservation and from an
 * invoice's dialog, prefilled with the default invoice mail; and the automation event
 * "invoice sent", whichever way the invoice was attached.
 */
final class InvoiceMailTest extends WebTestCase
{
    private const OPEN = 1;
    private const PAID = 2;
    private const CANCELED = 4;

    /** @var list<int> */
    private array $templateIds = [];
    /** @var list<int> */
    private array $workflowIds = [];
    /** @var list<int> */
    private array $variantIds = [];

    public function testFromTheConversationsEveryInvoiceThatIsNotCancelledIsAttached(): void
    {
        $client = $this->authenticatedClient();
        $template = $this->createDefaultInvoiceMail();
        $reservation = $this->createReservation($this->createBooker('guest-'.bin2hex(random_bytes(4)).'@example.com'));
        $older = $this->createInvoice([$reservation], '2026-05-01', self::PAID, 'older@example.com');
        $newer = $this->createInvoice([$reservation], '2026-06-01', self::OPEN, 'accounts@example.com');
        $cancelled = $this->createInvoice([$reservation], '2026-07-01', self::CANCELED, 'cancelled@example.com');

        $crawler = $client->request('GET', sprintf('/reservation/get/%d', $reservation->getId()));
        $crawler = $this->open($client, $crawler->filter('#correspondence-send-invoice'));

        self::assertResponseIsSuccessful();
        self::assertSame((string) $template->getId(), $crawler->filter('#template-form input[name="templateId"]')->attr('value'));
        self::assertSame('accounts@example.com', $crawler->filter('#template-to')->attr('value'), 'The address of the newest invoice');
        self::assertSame('Rechnung '.$newer->getNumber(), $crawler->filter('#template-subject')->attr('value'));
        self::assertStringContainsString('Ihre Rechnung '.$newer->getNumber(), $crawler->filter('#editor1')->text());
        $attached = $crawler->filter('#template-form [data-test="attachment"]')->each(static fn (Crawler $item): string => $item->text());
        self::assertCount(2, $attached);
        self::assertStringContainsString((string) $older->getNumber(), implode(' ', $attached));
        self::assertStringContainsString((string) $newer->getNumber(), implode(' ', $attached));
        self::assertStringNotContainsString((string) $cancelled->getNumber(), implode(' ', $attached));
        self::assertSame([], $this->mailsFor($reservation), 'Opening the editor sends nothing.');

        $this->send($client, $crawler, $template, 'accounts@example.com');

        $mails = $this->mailsFor($reservation);
        self::assertCount(1, $mails);
        self::assertSame('accounts@example.com', $mails[0]->getRecipient());
        self::assertCount(2, $mails[0]->getChildren(), 'The mail keeps both invoices.');
    }

    public function testFromTheInvoiceJustItIsAttachedForEveryRoomAndTheDialogReturnsToIt(): void
    {
        $client = $this->authenticatedClient();
        $template = $this->createDefaultInvoiceMail();
        $booker = $this->createBooker('guest-'.bin2hex(random_bytes(4)).'@example.com');
        $first = $this->createReservation($booker);
        $second = $this->createReservation($booker);
        $invoice = $this->createInvoice([$first, $second], '2026-06-01', self::OPEN, null);
        $this->createInvoice([$first], '2026-05-01', self::OPEN, null);

        $crawler = $client->request('GET', sprintf('/invoices/get/%d/', $invoice->getId()));
        $crawler = $this->open($client, $crawler->filter('#invoice-send-mail'));

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#template-form [data-test="attachment"]'));
        self::assertStringContainsString((string) $invoice->getNumber(), $crawler->filter('#template-form [data-test="attachment"]')->text());
        self::assertSame($booker->getEmails()[0], $crawler->filter('#template-to')->attr('value'), 'Without an address on the invoice the booker\'s');
        self::assertSame(sprintf('/invoices/get/%d/', $invoice->getId()), $crawler->filter('[data-correspondence-details-url-value]')->attr('data-correspondence-details-url-value'));

        $this->send($client, $crawler, $template, 'guest@example.com');

        foreach ([$first, $second] as $reservation) {
            $mails = $this->mailsFor($reservation);
            self::assertCount(1, $mails);
            self::assertCount(1, $mails[0]->getChildren());
        }
    }

    public function testTheMailAndTheInvoiceComeInTheBookersLanguage(): void
    {
        $client = $this->authenticatedClient();
        $mail = $this->createVariant($this->createDefaultInvoiceMail(), 'en')
            ->setSubject('Invoice [[ invoice.number ]]')
            ->setText('<p>Your invoice [[ invoice.number ]]</p>');
        $this->em()->flush();
        $pdfType = $this->em()->getRepository(TemplateType::class)->findOneBy(['name' => 'TEMPLATE_INVOICE_PDF']);
        $defaultPdf = $this->em()->getRepository(Template::class)->findOneBy(['templateType' => $pdfType, 'isDefault' => true, 'baseTemplate' => null])
            ?? throw new \RuntimeException('The sample data has no default invoice layout.');
        $pdf = $this->createVariant($defaultPdf, 'en');
        $booker = $this->createBooker('guest-'.bin2hex(random_bytes(4)).'@example.com');
        $booker->setLocale('en');
        $this->em()->flush();
        $reservation = $this->createReservation($booker);
        $invoice = $this->createInvoice([$reservation], '2026-06-01', self::OPEN, null);

        $crawler = $client->request('GET', sprintf('/invoices/get/%d/', $invoice->getId()));
        $crawler = $this->open($client, $crawler->filter('#invoice-send-mail'));

        self::assertResponseIsSuccessful();
        self::assertSame((string) $mail->getId(), $crawler->filter('#template-form input[name="templateId"]')->attr('value'));
        self::assertSame('Invoice '.$invoice->getNumber(), $crawler->filter('#template-subject')->attr('value'));
        self::assertStringContainsString('Your invoice '.$invoice->getNumber(), $crawler->filter('#editor1')->text());
        $files = $this->filesFor($reservation);
        self::assertCount(1, $files);
        self::assertSame($pdf->getId(), $files[0]->getTemplate()?->getId(), 'The invoice is rendered with the English layout.');
    }

    public function testWithoutADefaultInvoiceMailOrAnInvoiceToSendThereIsNoButton(): void
    {
        $client = $this->authenticatedClient();
        $reservation = $this->createReservation($this->createBooker('guest-'.bin2hex(random_bytes(4)).'@example.com'));
        $cancelled = $this->createInvoice([$reservation], '2026-06-01', self::CANCELED, null);
        $template = $this->createDefaultInvoiceMail();

        // Only a cancelled invoice: nothing to send
        $crawler = $client->request('GET', sprintf('/reservation/get/%d', $reservation->getId()));
        self::assertCount(1, $crawler->filter('[data-action="click->correspondence#start"]'));
        self::assertCount(0, $crawler->filter('#correspondence-send-invoice'));
        $crawler = $client->request('GET', sprintf('/invoices/get/%d/', $cancelled->getId()));
        self::assertCount(0, $crawler->filter('#invoice-send-mail'));

        // An invoice, but no default invoice mail (any more, for a dialog opened before)
        $open = $this->createInvoice([$reservation], '2026-06-02', self::OPEN, null);
        $crawler = $client->request('GET', sprintf('/reservation/get/%d', $reservation->getId()));
        $button = $crawler->filter('#correspondence-send-invoice');
        self::assertCount(1, $button);
        $this->em()->find(Template::class, $template->getId())?->setIsDefault(false);
        $this->em()->flush();

        $crawler = $client->request('GET', sprintf('/reservation/get/%d', $reservation->getId()));
        self::assertCount(0, $crawler->filter('#correspondence-send-invoice'));
        $crawler = $client->request('GET', sprintf('/invoices/get/%d/', $open->getId()));
        self::assertCount(0, $crawler->filter('#invoice-send-mail'));
        self::assertCount(1, $crawler->filter('#invoiceEditButton'));

        $client->request('POST', (string) $button->attr('data-url'), ['_token' => $button->attr('data-token')]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->filesFor($reservation));
    }

    public function testAForgedTokenPreparesNothing(): void
    {
        $client = $this->authenticatedClient();
        $this->createDefaultInvoiceMail();
        $reservation = $this->createReservation($this->createBooker('guest-'.bin2hex(random_bytes(4)).'@example.com'));
        $invoice = $this->createInvoice([$reservation], '2026-06-01', self::OPEN, null);

        foreach ([sprintf('/reservation/%d/invoice-mail', $reservation->getId()), sprintf('/reservation/invoice/%d/mail', $invoice->getId())] as $url) {
            $crawler = $client->request('POST', $url, ['_token' => 'forged']);

            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('#template-form'));
        }
        self::assertSame([], $this->filesFor($reservation));
    }

    public function testReadOnlyUsersHaveNoButtonAndCannotOpenIt(): void
    {
        $client = self::createClient();
        $this->createDefaultInvoiceMail();
        $reservation = $this->createReservation($this->createBooker('guest-'.bin2hex(random_bytes(4)).'@example.com'));
        $invoice = $this->createInvoice([$reservation], '2026-06-01', self::OPEN, null);
        $client->loginUser($this->createUser('ROLE_RESERVATIONS_RO'), 'main');

        $crawler = $client->request('GET', sprintf('/reservation/get/%d', $reservation->getId()));
        self::assertCount(0, $crawler->filter('#correspondence-send-invoice'));

        foreach ([sprintf('/reservation/%d/invoice-mail', $reservation->getId()), sprintf('/reservation/invoice/%d/mail', $invoice->getId())] as $url) {
            $client->request('POST', $url, ['_token' => 'any']);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertSame([], $this->filesFor($reservation));
    }

    /** The mail editor belongs to the reservations: without access to them, no button on the invoice. */
    public function testUsersOfInvoicesOnlyHaveNoButtonOnTheInvoice(): void
    {
        $client = self::createClient();
        $this->createDefaultInvoiceMail();
        $reservation = $this->createReservation($this->createBooker('guest-'.bin2hex(random_bytes(4)).'@example.com'));
        $invoice = $this->createInvoice([$reservation], '2026-06-01', self::OPEN, null);
        $client->loginUser($this->createUser('ROLE_INVOICES'), 'main');

        $crawler = $client->request('GET', sprintf('/invoices/get/%d/', $invoice->getId()));

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#invoiceEditButton'));
        self::assertCount(0, $crawler->filter('#invoice-send-mail'));
    }

    public function testSendingTheInvoiceLetsAnAutomationFollowUpUnlessItWasTakenOffTheMail(): void
    {
        $client = $this->authenticatedClient();
        $template = $this->createDefaultInvoiceMail();
        $this->automatePaidAfterSending();
        $reservation = $this->createReservation($this->createBooker('guest-'.bin2hex(random_bytes(4)).'@example.com'));
        $invoice = $this->createInvoice([$reservation], '2026-06-01', self::OPEN, 'accounts@example.com');

        // Taken off the mail before sending: not sent
        $crawler = $client->request('GET', sprintf('/invoices/get/%d/', $invoice->getId()));
        $crawler = $this->open($client, $crawler->filter('#invoice-send-mail'));
        $client->request('POST', '/correspondence/attachment/remove', [
            'id' => $crawler->filter('#template-form [data-attachment-id]')->attr('data-attachment-id'),
            '_csrf_token' => $crawler->filter('#template-form input[name="_csrf_token"]')->attr('value'),
        ]);
        self::assertResponseIsSuccessful();
        $this->send($client, $crawler, $template, 'accounts@example.com');
        self::assertSame(self::OPEN, $this->statusOf($invoice));

        $crawler = $client->request('GET', sprintf('/invoices/get/%d/', $invoice->getId()));
        $crawler = $this->open($client, $crawler->filter('#invoice-send-mail'));
        $this->send($client, $crawler, $template, 'accounts@example.com');
        self::assertSame(self::PAID, $this->statusOf($invoice));
    }

    public function testAnInvoiceAttachedByHandToAnyMailCountsAsSent(): void
    {
        $client = $this->authenticatedClient();
        $this->automatePaidAfterSending();
        $reservation = $this->createReservation($this->createBooker('guest-'.bin2hex(random_bytes(4)).'@example.com'));
        $invoice = $this->createInvoice([$reservation], '2026-06-01', self::OPEN, 'accounts@example.com');
        $mailTemplate = $this->em()->getRepository(Template::class)->createQueryBuilder('t')
            ->join('t.templateType', 'tt')->where('tt.name = :type')->andWhere('t.baseTemplate IS NULL')
            ->setParameter('type', 'TEMPLATE_RESERVATION_EMAIL')->setMaxResults(1)->getQuery()->getSingleResult();

        $client->request('POST', '/correspondence/select/reservation', ['createNew' => 'true', 'reservationid' => $reservation->getId()]);
        $client->request('POST', '/reservation/select/template', ['inProcess' => 'false']);
        $client->request('POST', '/reservation/select/template/'.$mailTemplate->getId(), ['inProcess' => 'true']);
        $client->request('POST', '/reservation/select/template', ['inProcess' => 'true', 'templateId' => $mailTemplate->getId(), 'to' => '', 'subject' => '', 'msg' => '']);
        $client->request('POST', '/correspondence/attachment/add', ['isInvoice' => 'true', 'id' => $invoice->getId()]);
        self::assertResponseIsSuccessful();
        $crawler = $client->request('POST', '/reservation/select/template/0', ['inProcess' => 'false']);
        self::assertCount(1, $crawler->filter('#template-form [data-test="attachment"]'));

        $this->send($client, $crawler, $mailTemplate, 'accounts@example.com');

        self::assertSame(self::PAID, $this->statusOf($invoice));
    }

    protected function tearDown(): void
    {
        if (null !== self::$kernel) {
            $em = $this->em();
            if ($em->isOpen()) {
                // Hidden, the templates are no default for the tests that follow
                foreach ($this->templateIds as $id) {
                    $em->getConnection()->executeStatement('UPDATE templates SET is_default = 0, hidden = 1 WHERE id = ?', [$id]);
                }
                // Taken off the template they translate, so that no other guest gets them
                foreach ($this->variantIds as $id) {
                    $em->getConnection()->executeStatement('UPDATE templates SET base_template_id = NULL, is_default = 0, hidden = 1 WHERE id = ?', [$id]);
                }
                foreach ($this->workflowIds as $id) {
                    $em->getConnection()->executeStatement('DELETE FROM workflow_logs WHERE workflow_id = ?', [$id]);
                    $em->getConnection()->executeStatement('DELETE FROM workflows WHERE id = ?', [$id]);
                }
            }
        }
        parent::tearDown();
    }

    /** Posts the button as correspondence#sendInvoice and invoices#sendMailAction do. */
    private function open(KernelBrowser $client, Crawler $button): Crawler
    {
        self::assertCount(1, $button);

        return $client->request('POST', (string) $button->attr('data-url'), ['_token' => $button->attr('data-token')]);
    }

    private function send(KernelBrowser $client, Crawler $editor, Template $template, string $to): void
    {
        $client->request('POST', '/correspondence/email/send', [
            '_csrf_token' => $editor->filter('#template-form input[name="_csrf_token"]')->attr('value'),
            'templateId' => $template->getId(),
            'to' => $to,
            'subject' => 'Rechnung',
            'msg' => '<p>Hallo</p>',
        ]);
        self::assertResponseIsSuccessful();
    }

    /** An automation that marks an invoice as paid once it was sent. */
    private function automatePaidAfterSending(): void
    {
        $workflow = (new Workflow())
            ->setName('Rechnung versendet → bezahlt '.bin2hex(random_bytes(3)))
            ->setTriggerType('invoice.sent')
            ->setActionType('change_invoice_status')
            ->setActionConfig(['status' => (string) self::PAID]);
        $this->em()->persist($workflow);
        $this->em()->flush();
        $this->workflowIds[] = (int) $workflow->getId();
    }

    private function createDefaultInvoiceMail(): Template
    {
        $template = new Template();
        $template->setName('Rechnung per Mail '.bin2hex(random_bytes(3)))
            ->setSubject('Rechnung [[ invoice.number ]]')
            ->setText('<p>Ihre Rechnung [[ invoice.number ]]</p>')
            ->setIsDefault(true);
        $template->setTemplateType($this->em()->getRepository(TemplateType::class)->findOneBy(['name' => 'TEMPLATE_INVOICE_EMAIL'])
            ?? throw new \RuntimeException('Template type missing.'));
        $this->em()->persist($template);
        $this->em()->flush();
        $this->templateIds[] = (int) $template->getId();

        return $template;
    }

    /** A language variant as the template editor makes it: a copy of the text and the PDF layout */
    private function createVariant(Template $base, string $locale): Template
    {
        $variant = self::getContainer()->get(TemplatesService::class)->createVariant($base, $locale, $base->getName().' '.$locale);
        $this->variantIds[] = (int) $variant->getId();

        return $variant;
    }

    /** @param list<Reservation> $reservations */
    private function createInvoice(array $reservations, string $date, int $status, ?string $email): Invoice
    {
        $invoice = new Invoice();
        $invoice->setNumber('MAIL-'.bin2hex(random_bytes(4)));
        $invoice->setDate(new \DateTime($date));
        $invoice->setStatus($status);
        $invoice->setLastname('Novak');
        $invoice->setEmail($email);
        foreach ($reservations as $reservation) {
            // After a request the client's kernel has a new entity manager
            $reservation = $this->em()->find(Reservation::class, $reservation->getId()) ?? throw new \RuntimeException('Reservation missing.');
            $invoice->addReservation($reservation);
            $reservation->addInvoice($invoice);
        }
        $this->em()->persist($invoice);
        $this->em()->flush();

        return $invoice;
    }

    private function statusOf(Invoice $invoice): int
    {
        $this->em()->clear();

        return (int) $this->em()->find(Invoice::class, $invoice->getId())?->getStatus();
    }

    /** @return MailCorrespondence[] */
    private function mailsFor(Reservation $reservation): array
    {
        $this->em()->clear();

        return $this->em()->getRepository(MailCorrespondence::class)->findBy(['reservation' => $reservation->getId()]);
    }

    /** @return FileCorrespondence[] */
    private function filesFor(Reservation $reservation): array
    {
        $this->em()->clear();

        return $this->em()->getRepository(FileCorrespondence::class)->findBy(['reservation' => $reservation->getId()]);
    }

    private function createBooker(string $email): Customer
    {
        $booker = new Customer();
        $booker->setSalutation('Frau');
        $booker->setLastname('Rechnung');
        $address = new CustomerAddresses();
        $address->setType('CUSTOMER_ADDRESS_TYPE_PRIVATE');
        $address->setEmail($email);
        $booker->addCustomerAddress($address);
        $this->em()->persist($address);
        $this->em()->persist($booker);
        $this->em()->flush();

        return $booker;
    }

    private function createReservation(Customer $booker): Reservation
    {
        $start = new \DateTime('+1100 days');
        $reservation = new Reservation();
        $reservation->setAppartment($this->em()->getRepository(Appartment::class)->findOneBy(['active' => true], ['id' => 'ASC']));
        $reservation->setReservationOrigin($this->em()->getRepository(ReservationOrigin::class)->findOneBy([], ['id' => 'ASC']));
        $reservation->setReservationStatus($this->em()->getRepository(ReservationStatus::class)->findOneBy([], ['id' => 'ASC']));
        $reservation->setPersons(1);
        $reservation->setStartDate($start);
        $reservation->setEndDate((clone $start)->modify('+2 days'));
        $reservation->setUuid(Uuid::v4());
        $reservation->setBooker($booker);
        $this->em()->persist($reservation);
        $this->em()->flush();

        return $reservation;
    }

    private function createUser(string $role): User
    {
        $user = new User();
        $user->setUsername('invoice-mail-'.bin2hex(random_bytes(3)))->setFirstname('Test')->setLastname('User')
            ->setEmail(sprintf('invoice-mail+%s@example.com', bin2hex(random_bytes(3))))->setPassword('not-used-for-login')->setActive(true);
        $user->setRole($this->em()->getRepository(Role::class)->findOneBy(['role' => $role]));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function authenticatedClient(): KernelBrowser
    {
        $client = self::createClient();
        $admin = $this->em()->getRepository(User::class)->findOneBy(['username' => 'test-admin'])
            ?? throw new \RuntimeException('Prepared test admin missing.');
        $client->loginUser($admin, 'main');

        return $client;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
