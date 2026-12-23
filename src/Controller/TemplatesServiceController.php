<?php

declare(strict_types=1);

/*
 * This file is part of the guesthouse administration package.
 *
 * (c) Alexander Elchlepp <alex.pensionsverwaltung>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Controller;

use App\Dto\CustomFontFamily;
use App\Entity\Template;
use App\Entity\TemplateType;
use App\Exception\CustomFontException;
use App\Service\CSRFProtectionService;
use App\Service\CustomFontManager;
use App\Service\FileUploader;
use App\Service\Localization\GuestLocaleService;
use App\Service\TemplatePreview\TemplatePreviewProviderRegistry;
use App\Service\TemplateSchemaService;
use App\Service\TemplatesService;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

#[Route(path: '/settings/templates')]
#[IsGranted('ROLE_ADMIN')]
class TemplatesServiceController extends AbstractController
{
    /**
     * Index-View.
     */
    #[Route('/', name: 'settings.templates.overview', methods: ['GET'])]
    public function indexAction(
        ManagerRegistry $doctrine,
        CsrfTokenManagerInterface $csrfTokenManager,
    ): Response {
        $em = $doctrine->getManager();
        $templates = $em->getRepository(Template::class)->findAll();
        $operationsTemplates = $em->getRepository(Template::class)->loadByTypeName(['TEMPLATE_OPERATIONS_PDF']);
        $registrationTemplates = $em->getRepository(Template::class)->loadByTypeName(['TEMPLATE_REGISTRATION_PDF']);
        $operationsTemplatesMissing = empty($operationsTemplates) || empty($registrationTemplates);

        return $this->render('Templates/index.html.twig', [
            'templates' => $templates,
            'operationsTemplatesMissing' => $operationsTemplatesMissing,
            'importToken' => $csrfTokenManager->getToken('templates.import.operations')->getValue(),
        ]);
    }

    #[Route('/fonts', name: 'settings.templates.fonts.manage', methods: ['GET'])]
    public function manageFonts(
        CustomFontManager $customFonts,
        CsrfTokenManagerInterface $csrfTokenManager,
    ): Response {
        return $this->render('Templates/_fonts_modal.html.twig', [
            'fontUploadToken' => $csrfTokenManager->getToken('templates.fonts.upload')->getValue(),
            'customFonts' => $customFonts->getFamilies(),
        ]);
    }

    /**
     * Full-page template workspace with edit + preview tabs.
     */
    #[Route('/{id}/edit-page', name: 'settings.templates.edit.page', methods: ['GET'])]
    public function editPageAction(
        ManagerRegistry $doctrine,
        CSRFProtectionService $csrf,
        TemplatesService $templatesService,
        TemplatePreviewProviderRegistry $previewRegistry,
        CustomFontManager $customFonts,
        Template $template
    ): Response {
        $em = $doctrine->getManager();
        $types = $em->getRepository(TemplateType::class)->findAll();
        $provider = $previewRegistry->getProvider($template);

        return $this->render('Templates/templates_workspace.html.twig', [
            'template' => $template,
            'types' => $types,
            'token' => $csrf->getCSRFTokenForForm(),
            'provider' => $provider,
            'contextDefinition' => $provider ? $provider->getPreviewContextDefinition() : [],
            'context' => $provider ? $provider->buildSampleContext() : [],
            'pdfParams' => $templatesService->parseTemplateParams($template->getParams()),
            'formatDefaultMargins' => TemplatesService::FORMAT_DEFAULT_MARGINS,
            'customFontFamilies' => $customFonts->getFamilies(),
            'customFontOptions' => $this->customFontOptions($customFonts),
        ]);
    }

    /**
     * Full-page workspace for creating a new template.
     */
    #[Route('/new-page', name: 'settings.templates.new.page', methods: ['GET'])]
    public function newPageAction(
        ManagerRegistry $doctrine,
        CSRFProtectionService $csrf,
        TemplatesService $templatesService,
        CustomFontManager $customFonts,
    ): Response {
        $em = $doctrine->getManager();
        $template = new Template();
        $template->setId('new');
        $types = $em->getRepository(TemplateType::class)->findAll();

        return $this->render('Templates/templates_workspace.html.twig', [
            'template' => $template,
            'types' => $types,
            'token' => $csrf->getCSRFTokenForForm(),
            'provider' => null,
            'contextDefinition' => [],
            'context' => [],
            'pdfParams' => $templatesService->parseTemplateParams($template->getParams()),
            'isNew' => true,
            'formatDefaultMargins' => TemplatesService::FORMAT_DEFAULT_MARGINS,
            'customFontFamilies' => $customFonts->getFamilies(),
            'customFontOptions' => $this->customFontOptions($customFonts),
        ]);
    }

    /**
     * Create new entity.
     */
    #[Route('/create', name: 'settings.templates.create', methods: ['POST'])]
    public function createAction(ManagerRegistry $doctrine, CSRFProtectionService $csrf, TemplatesService $ts, TranslatorInterface $translator, Request $request): Response
    {
        $error = false;
        if ($csrf->validateCSRFToken($request)) {
            $template = $ts->getEntityFromForm($request, 'new');
            $conflict = $ts->findPaymentMeansConflict($template);

            // check for mandatory fields
            if (0 == strlen($template->getName())) {
                $error = true;
                $this->addFlash('warning', 'flash.mandatory');
            } elseif (null !== $conflict) {
                $error = true;
                $this->addFlash('warning', $this->paymentMeansConflictMessage($translator, $template, $conflict));
            } elseif ($ts->leavesNoUnboundInvoiceTemplate($template)) {
                $error = true;
                $this->addFlash('warning', 'templates.flash.payment_means.no_unbound');
            } elseif (null !== $violation = $ts->findSandboxViolation($template)) {
                $error = true;
                $this->addFlash('warning', $violation);
            } else {
                $em = $doctrine->getManager();
                $em->persist($template);
                $em->flush();

                // add succes message
                $this->addFlash('success', 'templates.flash.create.success');
            }
        }

        return $this->render('feedback.html.twig', [
            'error' => $error,
        ]);
    }

    /**
     * update entity end show update result.
     *
     * @param int|string $id Route ID, including numeric strings
     */
    #[Route('/{id}/edit', name: 'settings.templates.edit', methods: ['POST'], defaults: ['id' => '0'])]
    public function editAction(ManagerRegistry $doctrine, CSRFProtectionService $csrf, TemplatesService $ts, TranslatorInterface $translator, Request $request, $id): Response
    {
        $error = false;
        if ($csrf->validateCSRFToken($request)) {
            $template = $ts->getEntityFromForm($request, $id);
            $em = $doctrine->getManager();
            $conflict = $ts->findPaymentMeansConflict($template);

            // check for mandatory fields
            if (0 == strlen($template->getName())) {
                $error = true;
                $this->addFlash('warning', 'flash.mandatory');
                // stop auto commit of doctrine with invalid field values
                $em->clear();
            } elseif (null !== $conflict) {
                $error = true;
                $this->addFlash('warning', $this->paymentMeansConflictMessage($translator, $template, $conflict));
                $em->clear();
            } elseif ($ts->leavesNoUnboundInvoiceTemplate($template)) {
                $error = true;
                $this->addFlash('warning', 'templates.flash.payment_means.no_unbound');
                $em->clear();
            } elseif (null !== $violation = $ts->findSandboxViolation($template)) {
                $error = true;
                $this->addFlash('warning', $violation);
                $em->clear();
            } else {
                $em->persist($template);
                $em->flush();

                // add succes message
                $this->addFlash('success', 'templates.flash.edit.success');
            }
        }

        return $this->render('feedback.html.twig', [
            'error' => $error,
        ]);
    }

    /**
     * Language variant of a template in a further guest language, opened in the editor for
     * translation.
     */
    #[Route('/{id}/variant', name: 'settings.templates.variant.create', methods: ['POST'])]
    public function createVariantAction(TemplatesService $ts, GuestLocaleService $guestLocales, Request $request, Template $template): Response
    {
        $locale = $request->request->getString('locale');
        if (!$this->isCsrfTokenValid('template-variant'.$template->getId(), $request->request->getString('_token'))) {
            $this->addFlash('warning', 'flash.invalidtoken');
        } elseif ($template->isVariant() || !\in_array($locale, $guestLocales->extraLocales(), true) || null !== $template->getVariant($locale)) {
            $this->addFlash('warning', 'templates.flash.variant.invalid');
        } else {
            $name = \sprintf('%s (%s)', $template->getName(), $guestLocales->languageName($locale, false));
            $variant = $ts->createVariant($template, $locale, $name);
            $this->addFlash('success', 'templates.flash.variant.created');

            return $this->redirectToRoute('settings.templates.edit.page', ['id' => $variant->getId()]);
        }

        return $this->redirectToRoute('settings.templates.overview');
    }

    /**
     * delete entity.
     */
    #[Route('/{id}/delete', name: 'settings.templates.delete', methods: ['DELETE'])]
    public function deleteAction(TemplatesService $ts, Request $request, Template $template): Response
    {
        if ($this->isCsrfTokenValid('delete'.$template->getId(), $request->request->get('_token'))) {
            $countCor = $template->getCorrespondences()->count();

            if ($countCor > 0) {
                $this->addFlash('warning', 'templates.flash.delete.inuse.reservations');
            } elseif (!$template->getVariants()->isEmpty()) {
                // Variants may have been sent already; each one goes on its own first.
                $this->addFlash('warning', 'templates.flash.delete.has_variants');
            } elseif ($ts->leavesNoUnboundInvoiceTemplate($template, true)) {
                $this->addFlash('warning', 'templates.flash.payment_means.no_unbound');
            } else {
                $template = $ts->deleteEntity($template->getId());
                if ($template) {
                    $this->addFlash('success', 'templates.flash.delete.success');
                }
            }
        } else {
            $this->addFlash('warning', 'flash.invalidtoken');
        }

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    /**
     * Render preview HTML from live editor content without page reload.
     */
    #[Route('/{id}/preview/render', name: 'settings.templates.preview.render', methods: ['POST'])]
    public function previewRenderAction(
        TemplatesService $templatesService,
        TemplatePreviewProviderRegistry $previewRegistry,
        Request $request,
        TranslatorInterface $translator,
        Template $template
    ): Response {
        $provider = $previewRegistry->getProvider($template);
        if (!$provider) {
            return $this->json([
                'html' => '',
                'warning' => 'templates.preview.noprovider',
                'warningText' => $translator->trans('templates.preview.noprovider'),
                'warningVars' => [],
            ]);
        }

        $contextDefinition = $provider->getPreviewContextDefinition();
        $sampleContext = $provider->buildSampleContext();
        $submittedContext = $request->request->all('previewContext');
        $allowedKeys = array_map(static fn (array $field) => $field['name'] ?? '', $contextDefinition);
        $allowedKeys = array_filter($allowedKeys, static fn (string $key) => '' !== $key);
        $filteredContext = array_intersect_key($submittedContext, array_flip($allowedKeys));
        $context = array_merge($sampleContext, $filteredContext);

        if (empty(array_filter($submittedContext, static fn ($value) => null !== $value && '' !== $value))) {
            $context = $sampleContext;
        }

        try {
            $params = $templatesService->inTemplateLanguage($template, static fn (): array => $provider->buildPreviewRenderParams($template, $context));
        } catch (\Throwable) {
            return $this->json([
                'html' => '',
                'warning' => 'templates.preview.render.error.generic',
                'warningText' => $translator->trans('templates.preview.render.error.generic'),
                'warningVars' => [],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $templateText = trim((string) $request->request->get('previewText', ''));
        if ('' === $templateText) {
            $templateText = (string) $template->getText();
        }
        $hostTypeName = $template->getTemplateType()?->getName();
        try {
            $html = $templatesService->inTemplateLanguage($template, static fn (): string => $templatesService->renderTemplateString($templateText, $params, $hostTypeName, $template->getLocale()));
        } catch (\Throwable $e) {
            return $this->json([
                'html' => '',
                'warning' => 'templates.preview.render.error.generic',
                'warningText' => $e->getMessage(),
                'warningVars' => [],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Render the subject line with the same context (best-effort; a broken
        // placeholder there should not hide the successfully rendered body).
        $subject = null;
        $subjectError = null;
        $previewSubject = trim((string) $request->request->get('previewSubject', ''));
        if ('' !== $previewSubject) {
            try {
                $subject = $templatesService->inTemplateLanguage($template, static fn (): string => $templatesService->renderSubjectString($previewSubject, $params));
            } catch (\Throwable $e) {
                $subjectError = $e->getMessage();
            }
        }

        return $this->json([
            'html' => $html,
            'subject' => $subject,
            'subjectError' => $subjectError,
            'warning' => $params['_previewWarning'] ?? null,
            'warningText' => !empty($params['_previewWarning'])
                ? (string) $translator->trans(
                    (string) $params['_previewWarning'],
                    is_array($params['_previewWarningVars'] ?? null) ? $params['_previewWarningVars'] : []
                )
                : null,
            'warningVars' => $params['_previewWarningVars'] ?? [],
        ]);
    }

    /**
     * Generate a PDF preview stream for PDF-based templates.
     */
    #[Route('/{id}/preview/pdf', name: 'settings.templates.preview.pdf', methods: ['POST'])]
    public function previewPdfAction(
        TemplatesService $templatesService,
        TemplatePreviewProviderRegistry $previewRegistry,
        Request $request,
        TranslatorInterface $translator,
        Template $template
    ): Response {
        $provider = $previewRegistry->getProvider($template);
        if (!$provider) {
            if ($request->isXmlHttpRequest()) {
                return $this->json([
                    'error' => 'templates.preview.noprovider',
                ], Response::HTTP_BAD_REQUEST);
            }

            $this->addFlash('warning', 'templates.preview.noprovider');

            return $this->redirectToRoute('settings.templates.edit.page', ['id' => $template->getId()]);
        }

        $contextDefinition = $provider->getPreviewContextDefinition();
        $submittedContext = $request->request->all('previewContext');
        $allowedKeys = array_map(static fn (array $field) => $field['name'] ?? '', $contextDefinition);
        $allowedKeys = array_filter($allowedKeys, static fn (string $key) => '' !== $key);
        $filteredContext = array_intersect_key($submittedContext, array_flip($allowedKeys));
        $context = array_merge($provider->buildSampleContext(), $filteredContext);

        if (empty(array_filter($submittedContext, static fn ($value) => null !== $value && '' !== $value))) {
            $context = $provider->buildSampleContext();
        }

        try {
            $params = $templatesService->inTemplateLanguage($template, static fn (): array => $provider->buildPreviewRenderParams($template, $context));
        } catch (\Throwable) {
            $message = $translator->trans('templates.preview.render.error.generic');
            if ($request->isXmlHttpRequest()) {
                return $this->json(['error' => $message], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $this->addFlash('warning', $message);

            return $this->redirectToRoute('settings.templates.edit.page', ['id' => $template->getId()]);
        }

        $templateText = trim((string) $request->request->get('previewText', ''));
        if ('' === $templateText) {
            $templateText = (string) $template->getText();
        }
        $hostTypeName = $template->getTemplateType()?->getName();
        try {
            $html = $templatesService->inTemplateLanguage($template, static fn (): string => $templatesService->renderTemplateString($templateText, $params, $hostTypeName, $template->getLocale()));
        } catch (\Throwable $e) {
            if ($request->isXmlHttpRequest()) {
                return $this->json([
                    'error' => $e->getMessage(),
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $this->addFlash('warning', $e->getMessage());

            return $this->redirectToRoute('settings.templates.edit.page', ['id' => $template->getId()]);
        }
        $pdfOutput = $templatesService->getPDFOutput($html, 'Template-Preview-'.$template->getId(), $template);

        $response = new Response($pdfOutput);
        $response->headers->set('Content-Type', 'application/pdf');
        $response->headers->set('Content-Disposition', 'inline; filename=\"Template-Preview-'.$template->getId().'.pdf\"');

        return $response;
    }

    /**
     * Import default operations report templates from the examples repository.
     */
    #[Route('/import/operations', name: 'settings.templates.import.operations', methods: ['POST'])]
    public function importOperationsTemplatesAction(
        ManagerRegistry $doctrine,
        CsrfTokenManagerInterface $csrfTokenManager,
        TemplatesService $templatesService,
        Request $request
    ): Response {
        $token = new CsrfToken('templates.import.operations', (string) $request->request->get('_csrf_token'));
        if (!$csrfTokenManager->isTokenValid($token)) {
            $this->addFlash('warning', 'flash.invalidtoken');

            return $this->redirectToRoute('settings.templates.overview');
        }

        $em = $doctrine->getManager();
        $type = $em->getRepository(TemplateType::class)->findOneBy(['name' => 'TEMPLATE_OPERATIONS_PDF']);
        if (!$type instanceof TemplateType) {
            $this->addFlash('warning', 'templates.operations.import.missing_type');

            return $this->redirectToRoute('settings.templates.overview');
        }

        $existingOperations = $em->getRepository(Template::class)->loadByTypeName(['TEMPLATE_OPERATIONS_PDF']);
        $existingRegistration = $em->getRepository(Template::class)->loadByTypeName(['TEMPLATE_REGISTRATION_PDF']);
        $needsOperationsImport = empty($existingOperations);
        $needsRegistrationImport = empty($existingRegistration);
        if (!$needsOperationsImport && !$needsRegistrationImport) {
            $this->addFlash('info', 'templates.operations.import.already_present');

            return $this->redirectToRoute('settings.templates.overview');
        }

        $baseUrl = TemplatesService::EXAMPLES_BASE_URL;
        $imported = 0;
        if ($needsOperationsImport) {
            $entries = $templatesService->getOperationsTemplateDefinitions();
            $imported += $templatesService->importTemplates($type, $entries, $baseUrl);
        }
        if ($needsRegistrationImport) {
            $registrationType = $em->getRepository(TemplateType::class)->findOneBy(['name' => 'TEMPLATE_REGISTRATION_PDF']);
            if ($registrationType instanceof TemplateType) {
                $registrationEntries = $templatesService->getRegistrationTemplateDefinitions();
                $imported += $templatesService->importTemplates($registrationType, $registrationEntries, $baseUrl);
            }
        }

        if ($imported > 0) {
            $em->flush();
            $this->addFlash('success', 'templates.operations.import.success');
        } else {
            $this->addFlash('warning', 'templates.operations.import.failed');
        }

        return $this->redirectToRoute('settings.templates.overview');
    }

    /**
     * Return available snippets for the given template type.
     */
    #[Route('/snippets/{id}', name: 'settings.templates.preview.snippets', methods: ['GET'], defaults: ['id' => '1'])]
    public function getSnippetsForEditor(
        TemplatePreviewProviderRegistry $previewRegistry,
        TranslatorInterface $translator,
        Environment $twig,
        LocaleSwitcher $localeSwitcher,
        GuestLocaleService $guestLocales,
        Request $request,
        TemplateType $id
    ): Response {
        $template = new Template();
        $template->setTemplateType($id);
        $provider = $previewRegistry->getProvider($template);

        if (!$provider) {
            return $this->json([]);
        }

        // A language variant inserts the snippets' fixed texts in its own language.
        $locale = $request->query->getString('locale');
        $contentLocale = $guestLocales->isGuestLocale($locale) ? $locale : $localeSwitcher->getLocale();

        $snippets = $provider->getAvailableSnippets();
        foreach ($snippets as &$snippet) {
            if (!empty($snippet['label'])) {
                $snippet['label'] = $translator->trans($snippet['label']);
            }
            if (!empty($snippet['description'])) {
                $snippet['description'] = $translator->trans($snippet['description']);
            }
            if (!empty($snippet['group'])) {
                $snippet['group'] = $translator->trans($snippet['group']);
            }
            if (!empty($snippet['content']) && is_string($snippet['content'])) {
                try {
                    // Render snippet labels/text (e.g. {{ '...'|trans }}) while
                    // keeping pseudo-twig placeholders ([[ ... ]]) untouched.
                    $content = $snippet['content'];
                    $snippet['content'] = $localeSwitcher->runWithLocale($contentLocale, static fn (): string => $twig->createTemplate($content)->render());
                } catch (\Throwable) {
                    // Keep original content if rendering fails for any snippet.
                }
            }
        }
        unset($snippet);

        return $this->json($snippets);
    }

    /**
     * Return the autocomplete schema for the given template type.
     *
     * The schema is a recursive property tree built via PHP Reflection
     * so the code-mode editor can offer context-aware suggestions.
     */
    #[Route('/schema/{id}', name: 'settings.templates.schema', methods: ['GET'], defaults: ['id' => '1'])]
    public function getSchemaForEditor(
        TemplatePreviewProviderRegistry $previewRegistry,
        TemplateSchemaService $schemaService,
        TemplateType $id
    ): Response {
        $template = new Template();
        $template->setTemplateType($id);
        $provider = $previewRegistry->getProvider($template);

        if (!$provider) {
            return $this->json([]);
        }

        $variableMap = $provider->getRenderParamsSchema();
        $schema = $schemaService->buildSchema($variableMap);
        $schema['app'] ??= $schemaService->buildAppSchema();

        return $this->json($schema);
    }

    /**
     * Return templates that can be embedded into templates of the given type.
     */
    #[Route('/embeddable/{id}', name: 'settings.templates.embeddable', methods: ['GET'])]
    public function getEmbeddableTemplates(
        TemplatesService $templatesService,
        TemplateType $id,
        Request $request
    ): Response {
        $excludeId = $request->query->has('exclude') ? (int) $request->query->get('exclude') : null;
        $templates = $templatesService->getEmbeddableTemplates($id, $excludeId);

        $result = array_map(static fn (Template $t) => [
            'id' => $t->getId(),
            'name' => $t->getName(),
            'typeName' => $t->getTemplateType()?->getName(),
        ], $templates);

        return $this->json(array_values($result));
    }

    #[Route('/fonts', name: 'settings.templates.fonts.upload', methods: ['POST'])]
    public function uploadFonts(
        Request $request,
        CustomFontManager $customFonts,
        TranslatorInterface $translator,
        LoggerInterface $logger,
    ): Response {
        if (!$this->isCsrfTokenValid('templates.fonts.upload', (string) $request->request->get('_csrf_token'))) {
            $this->addFlash('warning', 'flash.invalidtoken');

            return $this->redirectToRoute('settings.templates.overview');
        }

        $files = array_values(array_filter(
            $request->files->all('fonts'),
            static fn (mixed $file): bool => $file instanceof UploadedFile,
        ));
        if ([] === $files) {
            $this->addFlash('warning', 'templates.fonts.flash.no_file');

            return $this->redirectToRoute('settings.templates.overview');
        }

        $uploaded = 0;
        foreach ($files as $file) {
            try {
                $customFonts->upload($file);
                ++$uploaded;
            } catch (CustomFontException $e) {
                $filename = basename($file->getClientOriginalName());
                $logger->warning('Custom font upload failed.', [
                    'filename' => $filename,
                    'reason' => $e->translationKey,
                    'exception' => $e,
                ]);
                $this->addFlash('danger', $translator->trans('templates.fonts.flash.upload_failed', [
                    '%filename%' => $filename,
                    '%reason%' => $translator->trans($e->translationKey),
                ]));
            }
        }

        if ($uploaded > 0) {
            $this->addFlash('success', $translator->trans('templates.fonts.flash.uploaded', [
                '%count%' => $uploaded,
            ]));
        }

        return $this->redirectToRoute('settings.templates.overview');
    }

    #[Route(
        '/fonts/{alias}',
        name: 'settings.templates.fonts.delete',
        requirements: ['alias' => 'fhbcustom[0-9a-f]{16}'],
        methods: ['DELETE'],
    )]
    public function deleteFontFamily(Request $request, CustomFontManager $customFonts, string $alias): Response
    {
        if (!$this->isCsrfTokenValid('deletefont-'.$alias, (string) $request->request->get('_token'))) {
            $this->addFlash('warning', 'flash.invalidtoken');

            return new Response('', Response::HTTP_FORBIDDEN);
        }

        try {
            if ($customFonts->deleteFamily($alias)) {
                $this->addFlash('success', 'templates.fonts.flash.deleted');
            } else {
                $this->addFlash('warning', 'templates.fonts.flash.not_found');
            }
        } catch (CustomFontException) {
            $this->addFlash('danger', 'templates.fonts.validation.storage');

            return new Response('', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    #[Route(
        '/fonts/{alias}/{style}',
        name: 'settings.templates.fonts.file',
        requirements: ['alias' => 'fhbcustom[0-9a-f]{16}', 'style' => 'BI|B|I|R'],
        methods: ['GET'],
    )]
    public function fontFile(CustomFontManager $customFonts, string $alias, string $style): Response
    {
        $face = $customFonts->findFace($alias, $style);
        if (null === $face) {
            throw $this->createNotFoundException();
        }

        $response = new BinaryFileResponse($face->path);
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_INLINE,
            sprintf('%s-%s.%s', $alias, strtolower($style), $face->extension),
        );
        $response->headers->set('Content-Type', 'otf' === $face->extension ? 'font/otf' : 'font/ttf');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->setPrivate();
        $response->setMaxAge(3600);

        return $response;
    }

    #[Route('/upload', name: 'templates.upload', methods: ['POST'])]
    public function uploadImage(Request $request, FileUploader $fos, LoggerInterface $logger): Response
    {
        /** @var UploadedFile $imageFile */
        $imageFile = $request->files->get('file');
        if (!$fos->isValidImage($imageFile)) {
            return new Response('', Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }

        try {
            $name = $fos->upload($imageFile);
        } catch (\Symfony\Component\HttpFoundation\File\Exception\FileException $ex) {
            $logger->error('Template image upload failed.', ['exception' => $ex]);

            return new Response('', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->json([
            'location' => $fos->getPublicUrl($name),
        ]);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function customFontOptions(CustomFontManager $customFonts): array
    {
        return array_values(array_map(
            static fn (CustomFontFamily $family): array => [
                'value' => $family->alias.', '.$family->fallback,
                'label' => $family->name,
            ],
            array_filter(
                $customFonts->getFamilies(),
                static fn (CustomFontFamily $family): bool => $family->isUsable(),
            ),
        ));
    }

    private function paymentMeansConflictMessage(TranslatorInterface $translator, Template $template, Template $conflict): string
    {
        return $translator->trans('templates.flash.payment_means.conflict', [
            '%means%' => $translator->trans($template->getPaymentMeans()->name ?? ''),
            '%name%' => (string) $conflict->getName(),
        ]);
    }
}
