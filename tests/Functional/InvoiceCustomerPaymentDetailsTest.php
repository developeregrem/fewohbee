<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Enum\PaymentMeansCode;
use App\Entity\Invoice;
use App\Entity\InvoiceSettingsData;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The guest dialog of an invoice opens its payment details when the e-invoice lacks one of them.
 */
final class InvoiceCustomerPaymentDetailsTest extends WebTestCase
{
    /** @var list<object> */
    private array $created = [];

    protected function tearDown(): void
    {
        if ([] !== $this->created) {
            $em = $this->em();
            foreach (array_reverse($this->created) as $entity) {
                $managed = $em->find($entity::class, $entity->getId());
                if (null !== $managed) {
                    $em->remove($managed);
                }
            }
            $em->flush();
        }
        parent::tearDown();
    }

    public function testAMissingCardNumberOpensThePaymentDetails(): void
    {
        $client = self::createClient();
        $client->loginUser($this->admin(), 'main');
        $this->givenEinvoiceSettings();
        $invoice = $this->createInvoice(PaymentMeansCode::CARD_PAYMENT, cardNumber: null);

        $crawler = $client->request('GET', sprintf('/invoices/%d/edit/customer/change', $invoice->getId()));

        self::assertResponseIsSuccessful();
        $details = $crawler->filter('details:has(input[name$="[cardNumber]"])');
        self::assertCount(1, $details);
        self::assertNotNull($details->attr('open'), 'The card number field is shown right away');
        self::assertStringContainsString('beim Gast unter „Zahlungsangaben“', $crawler->filter('.einvoice-readiness')->text());
    }

    public function testThePaymentDetailsStayClosedWhenNothingIsMissing(): void
    {
        $client = self::createClient();
        $client->loginUser($this->admin(), 'main');
        $this->givenEinvoiceSettings();
        $invoice = $this->createInvoice(PaymentMeansCode::CARD_PAYMENT, cardNumber: '1234');

        $crawler = $client->request('GET', sprintf('/invoices/%d/edit/customer/change', $invoice->getId()));

        self::assertResponseIsSuccessful();
        self::assertNull($crawler->filter('details:has(input[name$="[cardNumber]"])')->attr('open'));
    }

    /** The readiness check needs active invoice settings; the seeded data may have none. */
    private function givenEinvoiceSettings(): void
    {
        $em = $this->em();
        if (null !== $em->getRepository(InvoiceSettingsData::class)->findOneBy(['isActive' => true])) {
            return;
        }
        $settings = new InvoiceSettingsData();
        $settings->setCompanyName('Hotel Test');
        $settings->setCompanyAddress('Musterweg 1');
        $settings->setCompanyPostCode('12345');
        $settings->setCompanyCity('Musterstadt');
        $settings->setCompanyCountry('DE');
        $settings->setContactName('Max Mustermann');
        $settings->setContactPhone('+49 30 123456');
        $settings->setContactMail('kontakt@example.com');
        $settings->setCompanyInvoiceMail('rechnung@example.com');
        $settings->setAccountIBAN('DE02120300000000202051');
        $settings->setAccountName('Hotel Test');
        $settings->setAccountBIC('BYLADEM1001');
        $settings->setEinvoiceProfile('en16931');
        $settings->setIsActive(true);
        $em->persist($settings);
        $em->flush();
        $this->created[] = $settings;
    }

    private function createInvoice(PaymentMeansCode $paymentMeans, ?string $cardNumber): Invoice
    {
        $invoice = new Invoice();
        $invoice->setNumber('PAY-'.bin2hex(random_bytes(4)));
        $invoice->setDate(new \DateTime('2026-09-01'));
        $invoice->setStatus(1);
        $invoice->setLastname('Karte');
        $invoice->setPaymentMeans($paymentMeans);
        $invoice->setCardNumber($cardNumber);
        $this->em()->persist($invoice);
        $this->em()->flush();
        $this->created[] = $invoice;

        return $invoice;
    }

    private function admin(): User
    {
        return $this->em()->getRepository(User::class)->findOneBy(['username' => 'test-admin'])
            ?? throw new \RuntimeException('Prepared test admin missing.');
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
