<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\AppSettings;
use App\Entity\User;
use App\Twig\ThemeExtension;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;

/**
 * Theme and colour scheme of the interface: the installation's theme in the general settings,
 * the user's own choice in the profile, both rendered into <html> by the server.
 */
final class ThemeSelectionTest extends WebTestCase
{
    public function testUserWithoutAChoiceSeesTheInstallationTheme(): void
    {
        $client = $this->authenticatedClient();
        $this->settings()->setTheme('forest');
        $this->em()->flush();

        $client->request('GET', '/profile/');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('html[data-theme="forest"]');
    }

    public function testUserChoosesThemeAndSchemeInTheProfile(): void
    {
        $client = $this->authenticatedClient();

        $crawler = $client->request('GET', '/profile/');
        $form = $crawler->filter('form[name="profile_appearance"]')->form();
        $form['profile_appearance[theme]'] = 'forest';
        $form['profile_appearance[themePreference]'] = 'dark';
        $client->submit($form);

        self::assertResponseRedirects('/profile/');
        $client->followRedirect();
        self::assertSelectorExists('html[data-theme="forest"][data-bs-theme="dark"]');
        $admin = $this->admin();
        self::assertSame('forest', $admin->getTheme());
        self::assertSame('dark', $admin->getThemePreference());
    }

    public function testOwnChoiceCanFollowTheInstallationAgain(): void
    {
        $client = $this->authenticatedClient();
        $this->admin()->setTheme('forest');
        $this->em()->flush();

        $crawler = $client->request('GET', '/profile/');
        $form = $crawler->filter('form[name="profile_appearance"]')->form();
        $form['profile_appearance[theme]'] = '';
        $client->submit($form);

        self::assertResponseRedirects('/profile/');
        self::assertNull($this->admin()->getTheme());
    }

    public function testUnknownThemeIsNotStored(): void
    {
        $client = $this->authenticatedClient();

        $crawler = $client->request('GET', '/profile/');
        $form = $crawler->filter('form[name="profile_appearance"]')->form();
        $values = $form->getPhpValues();
        $values['profile_appearance']['theme'] = 'neon';
        $client->request('POST', $form->getUri(), $values);

        self::assertResponseIsSuccessful();
        self::assertNull($this->admin()->getTheme());
    }

    /** "Automatic" renders the scheme the browser remembered, a fixed choice ignores it. */
    public function testRememberedSchemeAppliesOnlyToAutomatic(): void
    {
        $client = $this->authenticatedClient();
        $client->getCookieJar()->set(new Cookie(ThemeExtension::SCHEME_COOKIE, 'dark'));

        $this->admin()->setThemePreference('auto');
        $this->em()->flush();
        $client->request('GET', '/profile/');
        self::assertSelectorExists('html[data-bs-theme="dark"][data-theme-preference="auto"]');

        $this->admin()->setThemePreference('light');
        $this->em()->flush();
        $client->request('GET', '/profile/');
        self::assertSelectorExists('html[data-bs-theme="light"]');
    }

    public function testAdminSetsTheInstallationTheme(): void
    {
        $client = $this->authenticatedClient();

        $crawler = $client->request('GET', '/settings/general');
        $form = $crawler->filter('form[name="app_settings"]')->form();
        $form['app_settings[theme]'] = 'forest';
        $client->submit($form);

        self::assertResponseRedirects('/settings/general');
        self::assertSame('forest', $this->settings()->getTheme());
    }

    protected function tearDown(): void
    {
        if (null !== self::$kernel) {
            $em = $this->em();
            if ($em->isOpen()) {
                $this->admin()->setTheme(null)->setThemePreference('light');
                $this->settings()->setTheme('fewohbee');
                $em->flush();
            }
        }
        parent::tearDown();
    }

    private function admin(): User
    {
        $this->em()->clear();

        return $this->em()->getRepository(User::class)->findOneBy(['username' => 'test-admin']) ?? throw new \RuntimeException('Prepared test admin missing.');
    }

    private function settings(): AppSettings
    {
        return $this->em()->getRepository(AppSettings::class)->findOneBy([], ['id' => 'ASC']) ?? throw new \RuntimeException('Settings row missing.');
    }

    private function authenticatedClient(): KernelBrowser
    {
        $client = self::createClient();
        $client->loginUser($this->admin(), 'main');

        return $client;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
