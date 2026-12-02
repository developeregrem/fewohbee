<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig;

use App\Entity\AppSettings;
use App\Entity\User;
use App\Service\AppSettingsService;
use App\Service\Theme\ThemeRegistry;
use App\Twig\ThemeExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class ThemeExtensionTest extends TestCase
{
    public function testFixedSchemeOfTheUserIsRendered(): void
    {
        $user = (new User())->setThemePreference('dark');

        self::assertSame('dark', $this->extension($user, 'light')->colorScheme());
    }

    /** "Automatic": the scheme the browser last showed, so the page does not flash on load */
    public function testAutomaticSchemeFollowsTheRememberedScheme(): void
    {
        $user = (new User())->setThemePreference('auto');

        self::assertSame('dark', $this->extension($user, 'dark')->colorScheme());
        self::assertSame('light', $this->extension($user, 'light')->colorScheme());
    }

    public function testWithoutAnythingRememberedThePageStartsLight(): void
    {
        self::assertSame('light', $this->extension((new User())->setThemePreference('auto'), null)->colorScheme());
        self::assertSame('light', $this->extension(null, 'something')->colorScheme());
    }

    public function testLoginPageFollowsTheRememberedScheme(): void
    {
        self::assertSame('dark', $this->extension(null, 'dark')->colorScheme());
    }

    public function testThemeOfTheCurrentUser(): void
    {
        self::assertSame('forest', $this->extension((new User())->setTheme('forest'), null)->theme());
        self::assertSame('fewohbee', $this->extension(null, null)->theme());
    }

    private function extension(?User $user, ?string $rememberedScheme): ThemeExtension
    {
        $settingsService = $this->createStub(AppSettingsService::class);
        $settingsService->method('getSettings')->willReturn(new AppSettings());
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);
        $request = new Request(cookies: null === $rememberedScheme ? [] : [ThemeExtension::SCHEME_COOKIE => $rememberedScheme]);
        $requestStack = new RequestStack();
        $requestStack->push($request);

        return new ThemeExtension(new ThemeRegistry($settingsService), $security, $requestStack);
    }
}
