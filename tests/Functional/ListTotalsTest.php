<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Customer;
use App\Entity\Invoice;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The guest and the invoice list count every hit found, on each of their pages, and not only
 * the hits of the page shown.
 */
final class ListTotalsTest extends WebTestCase
{
    /** One more than a page holds */
    private const HITS = 21;

    private KernelBrowser $client;
    private string $mark;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
        $admin = $this->em()->getRepository(User::class)->findOneBy(['username' => 'test-admin']) ?? throw new \RuntimeException('Prepared test admin missing.');
        $this->client->loginUser($admin, 'main');
        $this->mark = 'Total'.bin2hex(random_bytes(4));
    }

    #[DataProvider('lists')]
    public function testEveryPageCountsAllHits(string $searchUrl): void
    {
        $this->createHits();

        foreach ([1, 2] as $page) {
            $this->client->request('POST', $searchUrl, ['search' => $this->mark, 'page' => (string) $page]);

            self::assertResponseIsSuccessful();
            self::assertMatchesRegularExpression('/\b'.self::HITS.'\b/', $this->client->getCrawler()->filter('.data-footer > span')->text(), 'Page '.$page);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function lists(): iterable
    {
        yield 'guests' => ['/customers/search'];
        yield 'invoices' => ['/invoices/search'];
    }

    private function createHits(): void
    {
        $em = $this->em();
        for ($i = 1; $i <= self::HITS; ++$i) {
            $customer = new Customer();
            $customer->setSalutation('Frau');
            $customer->setFirstname('Anna');
            $customer->setLastname($this->mark);
            $em->persist($customer);

            $invoice = new Invoice();
            $invoice->setNumber($this->mark.'-'.$i);
            $invoice->setDate(new \DateTime());
            $invoice->setStatus(1);
            $em->persist($invoice);
        }
        $em->flush();
    }

    protected function tearDown(): void
    {
        if (null !== self::$kernel) {
            $em = $this->em();
            $em->createQuery('DELETE FROM '.Customer::class.' c WHERE c.lastname = :mark')
                ->setParameter('mark', $this->mark)->execute();
            $em->createQuery('DELETE FROM '.Invoice::class.' i WHERE i.number LIKE :mark')
                ->setParameter('mark', $this->mark.'-%')->execute();
        }
        parent::tearDown();
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
