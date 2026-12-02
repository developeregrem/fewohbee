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

namespace App\Form;

use App\Entity\User;
use App\Service\Theme\ThemeRegistry;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/** How the interface looks for the user: theme (or the installation's) and colour scheme */
final class ProfileAppearanceType extends AbstractType
{
    public function __construct(
        private readonly ThemeRegistry $themes,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('theme', ChoiceType::class, [
                'label' => 'profile.design.label',
                // null follows the installation's theme, also when that changes later
                'choices' => ['profile.design.default' => null] + array_flip($this->themes->themes()),
                // the ids as values (with a null choice Symfony would number them)
                'choice_value' => static fn (?string $theme): string => $theme ?? '',
                'expanded' => true,
                'required' => false,
                'placeholder' => false,
                'help' => 'profile.design.help',
                'constraints' => [
                    new Assert\Choice(choices: $this->themes->ids()),
                ],
            ])
            ->add('themePreference', ChoiceType::class, [
                'label' => 'profile.theme.label',
                'choices' => [
                    'profile.theme.auto' => 'auto',
                    'profile.theme.dark' => 'dark',
                    'profile.theme.light' => 'light',
                ],
                'help' => 'profile.theme.help',
                'constraints' => [
                    new Assert\Choice(choices: ['auto', 'dark', 'light']),
                ],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => User::class,
        ]);
    }
}
