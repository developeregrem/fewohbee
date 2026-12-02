<?php

declare(strict_types=1);

namespace App\Tests\Unit\Theme;

use App\Entity\AppSettings;
use App\Entity\User;
use App\Service\AppSettingsService;
use App\Service\Theme\ThemeRegistry;
use PHPUnit\Framework\TestCase;

final class ThemeRegistryTest extends TestCase
{
    public function testUserWithoutAChoiceSeesTheInstallationTheme(): void
    {
        self::assertSame('forest', $this->registry('forest')->themeFor(new User()));
    }

    public function testOwnChoiceOfTheUserWins(): void
    {
        $user = (new User())->setTheme('forest');

        self::assertSame('forest', $this->registry('fewohbee')->themeFor($user));
    }

    public function testWithoutAUserTheInstallationThemeApplies(): void
    {
        self::assertSame('forest', $this->registry('forest')->themeFor(null));
    }

    /** A theme that is no longer shipped must not leave the page without any token values. */
    public function testThemeThatNoLongerExistsFallsBack(): void
    {
        $user = (new User())->setTheme('retired');

        self::assertSame('forest', $this->registry('forest')->themeFor($user));
        self::assertSame(ThemeRegistry::DEFAULT_THEME, $this->registry('retired')->themeFor(null));
    }

    public function testEmptyChoiceFollowsTheInstallation(): void
    {
        $user = (new User())->setTheme('');

        self::assertNull($user->getTheme());
    }

    public function testEveryThemeHasAStylesheet(): void
    {
        $registry = $this->registry('fewohbee');
        $stylesheets = (string) file_get_contents(\dirname(__DIR__, 3).'/assets/app.js');

        self::assertContains(ThemeRegistry::DEFAULT_THEME, $registry->ids());
        foreach ($registry->ids() as $id) {
            $file = \dirname(__DIR__, 3).'/assets/styles/themes/'.$id.'.css';
            self::assertFileExists($file);
            self::assertStringContainsString('[data-theme="'.$id.'"][data-bs-theme="dark"]', (string) file_get_contents($file));
            self::assertStringContainsString("import './styles/themes/".$id.".css';", $stylesheets);
        }
    }

    private function registry(string $installationTheme): ThemeRegistry
    {
        $settingsService = $this->createStub(AppSettingsService::class);
        $settingsService->method('getSettings')->willReturn((new AppSettings())->setTheme($installationTheme));

        return new ThemeRegistry($settingsService);
    }
}
