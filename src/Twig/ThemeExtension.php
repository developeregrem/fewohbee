<?php

declare(strict_types=1);

/*
 * This file is part of the guesthouse administration package.
 *
 * (c) Alexander Elchlepp <info@fewohbee.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Twig;

use App\Entity\User;
use App\Service\Theme\ThemeRegistry;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Theme and colour scheme of the page, rendered into <html> by base.html.twig so nothing changes
 * after the page has loaded.
 *
 * A fixed choice in the profile (light, dark) is rendered as it is. For "automatic" the server
 * cannot know the device's setting; theme_controller.js remembers the scheme it last showed in
 * a cookie, which is right unless the device switched in between (the controller then corrects
 * it after loading). Without the cookie (first visit) the page starts light.
 */
final class ThemeExtension extends AbstractExtension
{
    /** Written by theme_controller.js: the colour scheme the browser last showed */
    public const SCHEME_COOKIE = 'feb_scheme';

    private const SCHEMES = ['light', 'dark'];

    public function __construct(
        private readonly ThemeRegistry $themes,
        private readonly Security $security,
        private readonly RequestStack $requestStack,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('app_theme', $this->theme(...)),
            new TwigFunction('app_color_scheme', $this->colorScheme(...)),
        ];
    }

    public function theme(): string
    {
        return $this->themes->themeFor($this->user());
    }

    /** @return 'light'|'dark' */
    public function colorScheme(): string
    {
        $preference = $this->user()?->getThemePreference();
        if (\in_array($preference, self::SCHEMES, true)) {
            return $preference;
        }

        $remembered = $this->requestStack->getMainRequest()?->cookies->get(self::SCHEME_COOKIE);

        return 'dark' === $remembered ? 'dark' : 'light';
    }

    private function user(): ?User
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user : null;
    }
}
