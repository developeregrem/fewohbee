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

namespace App\Service\Theme;

use App\Entity\User;
use App\Service\AppSettingsService;

/**
 * The themes of the administration interface and which one a user sees.
 *
 * A theme only sets the design tokens (assets/styles/themes/<id>.css, scoped by the data-theme
 * attribute); markup and styles are the same for all of them. The installation has a default
 * theme (app settings), each user may choose another one in the profile. An id that is no
 * longer offered falls back to the default, so removing a theme never leaves a page unstyled.
 *
 * A new theme is a file in assets/styles/themes/ (pattern in tokens.css), imported in app.js and
 * listed in THEMES with a translated name.
 */
final class ThemeRegistry
{
    /** The theme of a fresh installation, and the last resort for an unknown id */
    public const DEFAULT_THEME = 'fewohbee';

    /** Id => translation key of the theme's name, in the order offered */
    private const THEMES = [
        'fewohbee' => 'theme.name.fewohbee',
        'forest' => 'theme.name.forest',
    ];

    public function __construct(
        private readonly AppSettingsService $settingsService,
    ) {
    }

    /** @return array<string, string> id => translation key of the name */
    public function themes(): array
    {
        return self::THEMES;
    }

    /** @return list<string> */
    public function ids(): array
    {
        return array_keys(self::THEMES);
    }

    public function has(?string $id): bool
    {
        return null !== $id && \array_key_exists($id, self::THEMES);
    }

    /** The theme of every user without a choice of their own */
    public function installationTheme(): string
    {
        $theme = $this->settingsService->getSettings()->getTheme();

        return $this->has($theme) ? $theme : self::DEFAULT_THEME;
    }

    /** The theme the user sees; without a user (login page) the installation's */
    public function themeFor(?User $user): string
    {
        $theme = $user?->getTheme();

        return $this->has($theme) ? $theme : $this->installationTheme();
    }
}
