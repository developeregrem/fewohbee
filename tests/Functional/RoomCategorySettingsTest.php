<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\RoomCategory;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class RoomCategorySettingsTest extends WebTestCase
{
    #[DataProvider('categoryDialogs')]
    public function testAcronymIsLimitedToFiveCharacters(bool $editing): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $admin = $em->getRepository(User::class)->findOneBy(['username' => 'test-admin']) ?? throw new \RuntimeException('Prepared test admin missing.');
        $client->loginUser($admin, 'main');

        $path = '/settings/category/new';
        if ($editing) {
            $category = $em->getRepository(RoomCategory::class)->findOneBy([], ['id' => 'ASC']) ?? throw new \RuntimeException('Sample room category missing.');
            $path = sprintf('/settings/category/%d/edit', $category->getId());
        }

        $crawler = $client->request('GET', $path);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#room_category_acronym[maxlength="5"]');

        $values = $crawler->filter('form[name="room_category"]')->form()->getPhpValues();
        $values['room_category']['name'] = 'Acronym test';
        $values['room_category']['acronym'] = 'ABCDEF';
        $client->request('POST', $path, $values);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#room_category_acronym.is-invalid');
    }

    /** @return iterable<string, array{bool}> */
    public static function categoryDialogs(): iterable
    {
        yield 'create' => [false];
        yield 'edit' => [true];
    }
}
