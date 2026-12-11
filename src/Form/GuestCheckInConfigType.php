<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Enum\GuestCheckInFieldMode;
use App\Entity\GuestCheckInConfig;
use App\Entity\Template;
use App\Service\PublicUrlService;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

class GuestCheckInConfigType extends AbstractType
{
    /** Field groups that can be hidden, offered or required, in the order they appear on the form. */
    public const FIELD_GROUPS = ['addressMode', 'birthdayMode', 'nationalityMode', 'idDocumentMode', 'contactMode', 'companyMode', 'companionsMode'];

    public function __construct(
        private readonly PublicUrlService $publicUrlService,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('enabled', CheckboxType::class, [
            'required' => false,
            'label' => 'guest_checkin.settings.enabled',
            'label_attr' => ['class' => 'checkbox-switch'],
            'constraints' => [
                // Links are built from the public address; without it nothing could be sent.
                new Assert\Callback(function (?bool $enabled, ExecutionContextInterface $context): void {
                    if (true === $enabled && null === $this->publicUrlService->getBaseUrl()) {
                        $context->buildViolation('guest_checkin.public_address_missing')->addViolation();
                    }
                }),
            ],
        ]);

        $builder->add('invitationTemplate', EntityType::class, [
            'class' => Template::class,
            'required' => false,
            'placeholder' => 'guest_checkin.settings.invitation_template_none',
            'label' => 'guest_checkin.settings.invitation_template',
            'help' => 'guest_checkin.settings.invitation_template_help',
            'choice_label' => 'name',
            // Reservation mails only; language variants follow their base template when sending.
            'query_builder' => static fn (EntityRepository $repository): QueryBuilder => $repository->createQueryBuilder('t')
                ->join('t.templateType', 'tt')
                ->where('tt.name = :type')
                ->andWhere('t.hidden = false')
                ->andWhere('t.baseTemplate IS NULL')
                ->setParameter('type', 'TEMPLATE_RESERVATION_EMAIL')
                ->orderBy('t.name', \SortDirection::Ascending),
        ]);

        $builder->add('extrasEnabled', CheckboxType::class, [
            'required' => false,
            'label' => 'guest_checkin.settings.extras_enabled',
            'help' => 'guest_checkin.settings.extras_enabled_help',
            'label_attr' => ['class' => 'checkbox-switch'],
        ]);

        foreach (self::FIELD_GROUPS as $field) {
            $builder->add($field, EnumType::class, [
                'class' => GuestCheckInFieldMode::class,
                // Company details are offered at most, see GuestCheckInConfig::setCompanyMode().
                'choices' => 'companyMode' === $field
                    ? [GuestCheckInFieldMode::HIDDEN, GuestCheckInFieldMode::OPTIONAL]
                    : GuestCheckInFieldMode::cases(),
                // For fellow travellers the mode says who is asked, not how a field behaves.
                'choice_label' => 'companionsMode' === $field
                    ? static fn (GuestCheckInFieldMode $mode): string => 'guest_checkin.companions_mode.'.$mode->value
                    : static fn (GuestCheckInFieldMode $mode): string => $mode->labelKey(),
                'label' => 'guest_checkin.settings.field.'.$field,
                'help' => 'guest_checkin.settings.field.'.$field.'_help',
            ]);
        }

        $builder
            ->add('introText', TextareaType::class, [
                'required' => false,
                'label' => 'guest_checkin.settings.intro_text',
                'help' => 'guest_checkin.settings.intro_text_help',
                'attr' => ['rows' => 4, 'maxlength' => 2000],
            ])
            ->add('privacyUrl', UrlType::class, [
                'required' => false,
                'default_protocol' => 'https',
                'label' => 'guest_checkin.settings.privacy_url',
                'attr' => ['maxlength' => 255, 'placeholder' => 'https://'],
            ])
            ->add('privacyText', TextareaType::class, [
                'required' => false,
                'label' => 'guest_checkin.settings.privacy_text',
                'help' => 'guest_checkin.settings.privacy_text_help',
                'attr' => ['rows' => 3, 'maxlength' => 2000],
            ])
            ->add('translations', ContentTranslationsType::class, [
                'fields' => [
                    'introText' => ['type' => TextareaType::class, 'max_length' => 2000, 'options' => ['attr' => ['rows' => 4]]],
                    // A privacy page per language; same rules as the base address.
                    'privacyUrl' => [
                        'type' => UrlType::class,
                        'max_length' => 255,
                        'constraints' => [new Assert\Url(protocols: ['https', 'http'], requireTld: true)],
                        'options' => ['default_protocol' => 'https', 'attr' => ['placeholder' => 'https://']],
                    ],
                    'privacyText' => ['type' => TextareaType::class, 'max_length' => 2000, 'options' => ['attr' => ['rows' => 3]]],
                ],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => GuestCheckInConfig::class,
        ]);
    }
}
