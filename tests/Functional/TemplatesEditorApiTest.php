<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\InvoicePosition;
use App\Entity\Template;
use App\Entity\TemplateType;
use App\Entity\User;
use App\Service\TemplatesService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class TemplatesEditorApiTest extends WebTestCase
{
    public function testSchemaEndpointReturnsInvoiceSchema(): void
    {
        $client = self::createClient();
        $client->loginUser($this->getAdminUser(), 'main');

        $type = $this->requireTemplateType('TEMPLATE_INVOICE_PDF');

        $client->request('GET', '/settings/templates/schema/'.$type->getId());

        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertArrayHasKey('invoice', $payload);
        self::assertArrayHasKey('vats', $payload);
        self::assertSame('entity', $payload['invoice']['type'] ?? null);
        self::assertSame('scalar', $payload['app']['properties']['user']['properties']['firstname']['type'] ?? null);
        self::assertArrayNotHasKey('password', $payload['app']['properties']['user']['properties']);
    }

    public function testSnippetsEndpointReturnsTranslatedOptionalDescriptions(): void
    {
        $client = self::createClient();
        $client->loginUser($this->getAdminUser(), 'main');

        $type = $this->requireTemplateType('TEMPLATE_INVOICE_PDF');
        $client->request('GET', '/settings/templates/snippets/'.$type->getId());

        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        $snippetsById = [];
        foreach ($payload as $snippet) {
            self::assertIsArray($snippet);
            $snippetsById[$snippet['id']] = $snippet;
        }

        self::assertSame('Gibt die Rechnungsnummer aus.', $snippetsById['invoice.number']['description'] ?? null);
        self::assertArrayNotHasKey('description', $snippetsById['invoice.firstname']);
    }

    public function testTheFurtherServicesOfAReservationAreInsertedAsTableLikeTheRooms(): void
    {
        $client = self::createClient();
        $client->loginUser($this->getAdminUser(), 'main');

        $type = $this->requireTemplateType('TEMPLATE_RESERVATION_EMAIL');
        $client->request('GET', '/settings/templates/snippets/'.$type->getId());

        self::assertResponseIsSuccessful();
        $snippets = array_column(json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR), 'content', 'id');
        $table = $snippets['reservation.misc_positions.table'] ?? '';
        self::assertMatchesRegularExpression('#<th>Leistung</th>\s*<th>Anzahl</th>\s*<th style="text-align: right;">Einzelpreis</th>\s*<th style="text-align: right;">Preis</th>#', $table);

        $breakfast = new InvoicePosition();
        $breakfast->setDescription('Frühstück');
        $breakfast->setAmount(4);
        $breakfast->setPrice('12.50');
        $templates = self::getContainer()->get(TemplatesService::class);

        $rendered = $templates->renderTemplateString($table, ['miscPositions' => [$breakfast], 'sumMisc' => '50,00']);
        self::assertMatchesRegularExpression('#<td>Frühstück</td>\s*<td>4</td>\s*<td style="text-align: right;">12,50 €</td>\s*<td style="text-align: right;">50,00 €</td>#', $rendered);
        self::assertStringContainsString('<td colspan="4" style="text-align: right;">50,00 €</td>', $rendered, 'The sum below, as on the invoice');
        self::assertStringNotContainsString('<table', $templates->renderTemplateString($table, ['miscPositions' => [], 'sumMisc' => '0,00']),
            'Without further services there is no empty table.');
    }

    public function testTheRoomTableOfAReservationListsTheSurchargeAboveItsSum(): void
    {
        $client = self::createClient();
        $client->loginUser($this->getAdminUser(), 'main');

        $type = $this->requireTemplateType('TEMPLATE_RESERVATION_EMAIL');
        $client->request('GET', '/settings/templates/snippets/'.$type->getId());

        self::assertResponseIsSuccessful();
        $snippets = array_column(json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR), 'content', 'id');
        $table = $snippets['reservation.apartment_positions.row'] ?? '';

        $surcharge = new InvoicePosition();
        $surcharge->setDescription('Aufschlag je weitere Person (4 Nächte × 3 Personen)');
        $surcharge->setAmount(12);
        $surcharge->setPrice('15.00');
        $templates = self::getContainer()->get(TemplatesService::class);

        $rendered = $templates->renderTemplateString($table, ['apartmentPositions' => [], 'apartmentModifierPositions' => [$surcharge], 'sumApartment' => '500,00']);
        self::assertMatchesRegularExpression('#<td colspan="4">Aufschlag je weitere Person \(4 Nächte × 3 Personen\)</td>\s*<td style="text-align: right;">180,00 €</td>\s*</tr>\s*<tr>\s*<td colspan="5" style="text-align: right;">500,00 €</td>#', $rendered,
            'The surcharge is a line of the room table, so the sum below adds up');
    }

    public function testPreviewRenderReturnsFriendlyErrorPayload(): void
    {
        $client = self::createClient();
        $client->loginUser($this->getAdminUser(), 'main');

        $type = $this->requireTemplateType('TEMPLATE_INVOICE_PDF');
        $template = $this->createTemplate(
            $type,
            'Invoice Error Template',
            '[[ invoice.__missing_property_for_test__ ]]'
        );

        $client->request('POST', '/settings/templates/'.$template->getId().'/preview/render', [
            'previewText' => '[[ invoice.__missing_property_for_test__ ]]',
        ], [], [
            'HTTP_X-Requested-With' => 'XMLHttpRequest',
        ]);

        self::assertResponseStatusCodeSame(422);
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('templates.preview.render.error.generic', $payload['warning'] ?? null);
        self::assertArrayHasKey('warningText', $payload);
        self::assertNotSame('', trim((string) ($payload['warningText'] ?? '')));
    }

    public function testPreviewRendersTheSignedInUser(): void
    {
        $client = self::createClient();
        $admin = $this->getAdminUser();
        $client->loginUser($admin, 'main');

        $text = '<p>[[ app.user.firstname ]] [[ app.user.lastname ]]</p>';
        $template = $this->createTemplate($this->requireTemplateType('TEMPLATE_INVOICE_PDF'), 'Signature Template', $text);

        $client->request('POST', '/settings/templates/'.$template->getId().'/preview/render', [
            'previewText' => $text,
        ], [], [
            'HTTP_X-Requested-With' => 'XMLHttpRequest',
        ]);

        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertStringContainsString($admin->getFirstname().' '.$admin->getLastname(), (string) ($payload['html'] ?? ''));
    }

    private function requireTemplateType(string $name): TemplateType
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get('doctrine')->getManager();

        $type = $em->getRepository(TemplateType::class)->findOneBy(['name' => $name]);
        if (!$type instanceof TemplateType) {
            self::fail(sprintf('TemplateType "%s" not found in test database.', $name));
        }

        return $type;
    }

    private function createTemplate(TemplateType $type, string $name, string $text): Template
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get('doctrine')->getManager();

        $template = new Template();
        $template->setName($name);
        $template->setTemplateType($type);
        $template->setText($text);
        $template->setIsDefault(false);
        $em->persist($template);
        $em->flush();

        return $template;
    }

    private function getAdminUser(): User
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get('doctrine')->getManager();
        $user = $em->getRepository(User::class)->findOneBy(['username' => 'test-admin']);

        if (!$user instanceof User) {
            self::fail('Admin user not found in test database.');
        }

        return $user;
    }
}
