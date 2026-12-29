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

namespace App\Service;

use App\Entity\Correspondence;
use App\Entity\Enum\PaymentMeansCode;
use App\Entity\FileCorrespondence;
use App\Entity\Invoice;
use App\Entity\MailAttachment;
use App\Entity\Reservation;
use App\Entity\Template;
use App\Entity\TemplateType;
use App\Repository\TemplateRepository;
use App\Service\TemplatePreview\TemplateRenderParamsResolver;
use App\Service\TemplateSandbox\TemplateSandbox;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Error\Error;
use Twig\Sandbox\SecurityError;
use Twig\Sandbox\SecurityNotAllowedFilterError;
use Twig\Sandbox\SecurityNotAllowedFunctionError;
use Twig\Sandbox\SecurityNotAllowedMethodError;
use Twig\Sandbox\SecurityNotAllowedPropertyError;
use Twig\Sandbox\SecurityNotAllowedTagError;
use Twig\Sandbox\SecurityNotAllowedTestError;

class TemplatesService
{
    public const EXAMPLES_BASE_URL = 'https://raw.githubusercontent.com/developeregrem/fewohbee-examples/master/templates/';
    private const MAX_INCLUDE_DEPTH = 5;
    /**
     * Default mPDF layout parameters for templates.
     */
    public const DEFAULT_TEMPLATE_PARAMS = [
        'format' => 'A4',
        'orientation' => 'P',
        'marginLeft' => 25.0,
        'marginRight' => 20.0,
        'marginTop' => 20.0,
        'marginBottom' => 20.0,
        'marginHeader' => 9.0,
        'marginFooter' => 9.0,
    ];
    public const FORMAT_DEFAULT_MARGINS = [
        'A4' => [
            'marginLeft' => 25.0,
            'marginRight' => 20.0,
            'marginTop' => 20.0,
            'marginBottom' => 20.0,
            'marginHeader' => 9.0,
            'marginFooter' => 9.0,
        ],
        'A5' => [
            'marginLeft' => 15.0,
            'marginRight' => 12.0,
            'marginTop' => 12.0,
            'marginBottom' => 12.0,
            'marginHeader' => 6.0,
            'marginFooter' => 6.0,
        ],
        'A6' => [
            'marginLeft' => 10.0,
            'marginRight' => 8.0,
            'marginTop' => 8.0,
            'marginBottom' => 8.0,
            'marginHeader' => 4.0,
            'marginFooter' => 4.0,
        ],
    ];

    public function __construct(
        private readonly TemplateSandbox $sandbox,
        private EntityManagerInterface $em,
        private RequestStack $requestStack,
        private MpdfService $mpdfs,
        private TranslatorInterface $translator,
        private TemplateRenderParamsResolver $renderParamsResolver,
        private readonly FilesystemOperator $exportStorage,
        private readonly ?LocaleSwitcher $localeSwitcher = null,
    ) {
    }

    /**
     * Extract form data and return Template object.
     */
    public function getEntityFromForm(Request $request, int|string $id = 'new'): Template
    {
        $template = new Template();
        if ('new' !== $id) {
            $template = $this->em->getRepository(Template::class)->find($id);
        }
        $templateId = $request->request->get('type-'.$id);
        $type = $this->em->getRepository(TemplateType::class)->find($templateId);
        if (!$type instanceof TemplateType) {
            // throw ""
        }
        // A language variant keeps the type of the template it translates.
        $type = $template->getBaseTemplate()?->getTemplateType() ?? $type;
        $template->setTemplateType($type);
        $template->setName(trim($request->request->get('name-'.$id)));
        $subject = trim((string) $request->request->get('subject-'.$id));
        $template->setSubject('' !== $subject ? $subject : null);
        $template->setText($request->request->get('text-'.$id));
        $template->setParams($this->buildTemplateParamsFromRequest($request, (string) $id));
        if ($request->request->has('default-'.$id) && !$template->isVariant()) {
            $template->setIsDefault(true);
        } else {
            $template->setIsDefault(false);
        }
        $template->setHidden($request->request->has('hidden-'.$id));
        $paymentMeans = (string) $request->request->get('paymentMeans-'.$id, '');
        // Only invoice templates can be bound; embedded ones are never picked, so they are not either.
        $template->setPaymentMeans(
            'TEMPLATE_INVOICE_PDF' === $type?->getName() && !$template->isHidden() && !$template->isVariant() && '' !== $paymentMeans
                ? PaymentMeansCode::tryFrom((int) $paymentMeans)
                : null
        );

        return $template;
    }

    /**
     * New language variant of a template: a copy of its text in $locale, to be translated by the
     * operator. Never the default and never bound to a payment means; the template it
     * translates stays in charge of both.
     */
    public function createVariant(Template $template, string $locale, string $name): Template
    {
        if ($template->isVariant() || null !== $template->getVariant($locale)) {
            throw new \InvalidArgumentException('Only one variant per language of a template of its own.');
        }

        $variant = new Template();
        $variant->setName(mb_substr($name, 0, 100))
            ->setSubject($template->getSubject())
            ->setText((string) $template->getText())
            ->setTemplateType($template->getTemplateType())
            ->setHidden($template->isHidden())
            ->setLocale($locale)
            ->setBaseTemplate($template);
        if (null !== $template->getParams()) {
            $variant->setParams($template->getParams());
        }
        $template->getVariants()->add($variant);

        $this->em->persist($variant);
        $this->em->flush();

        return $variant;
    }

    /**
     * Runs $render in the language of the template, so application texts (`|trans`), dates and
     * operator texts (`|localized`) match the wording of a language variant.
     *
     * @template T
     *
     * @param callable(): T $render
     *
     * @return T
     */
    public function inTemplateLanguage(Template $template, callable $render): mixed
    {
        $locale = $template->getLocale();
        if (null === $locale || null === $this->localeSwitcher) {
            return $render();
        }

        return $this->localeSwitcher->runWithLocale($locale, $render);
    }

    /**
     * Delete entity.
     */
    public function deleteEntity(int|string $id): bool
    {
        $template = $this->em->getRepository(Template::class)->find($id);

        $this->em->remove($template);
        $this->em->flush();

        return true;
    }

    public function renderTemplate(int $templateId, mixed $param): string
    {
        $template = $this->em->getRepository(Template::class)->find($templateId);
        if (!$template instanceof Template) {
            throw new \InvalidArgumentException($this->translator->trans('templates.notfound'));
        }

        return $this->inTemplateLanguage($template, function () use ($template, $param): string {
            $params = $this->renderParamsResolver->resolve($template, $param);

            $hostTypeName = $template->getTemplateType()?->getName();
            $text = $this->resolveTemplateIncludes($template->getText(), $hostTypeName, locale: $template->getLocale());
            $str = $this->replaceTwigSyntax($text);

            return $this->sandbox->render($str, $params);
        });
    }

    /**
     * Render raw template content using the pseudo-twig syntax replacements.
     *
     * @param array<string, mixed> $params
     * @param string|null          $locale Language of the template the text belongs to, for its includes
     */
    public function renderTemplateString(string $templateText, array $params, ?string $hostTypeName = null, ?string $locale = null): string
    {
        try {
            $text = $this->resolveTemplateIncludes($templateText, $hostTypeName, locale: $locale);
            $str = $this->replaceTwigSyntax($text);

            // Strict variables turn unknown placeholders into friendly errors instead of empty output.
            return $this->sandbox->render($str, $params, strictVariables: true);
        } catch (\Throwable $e) {
            throw new \RuntimeException($this->buildFriendlyTemplateErrorMessage($e), 0, $e);
        }
    }

    /**
     * Render a template's subject line, resolving placeholders against the same
     * entity context as the body. Falls back to the template name when no subject
     * is set. Loops/includes are intentionally not supported for subjects.
     */
    public function renderTemplateSubject(Template $template, mixed $param): string
    {
        $subject = trim((string) $template->getSubject());
        if ('' === $subject) {
            return (string) $template->getName();
        }

        return $this->inTemplateLanguage($template, function () use ($template, $param, $subject): string {
            $params = $this->renderParamsResolver->resolve($template, $param);

            return $this->renderSubjectString($subject, $params);
        });
    }

    /**
     * Render a one-line subject string with pre-built render params. Applies only the
     * pseudo-twig variable substitution (no includes, no loops) and enforces strict
     * variables so unknown placeholders surface a friendly error.
     *
     * @param array<string, mixed> $params
     */
    public function renderSubjectString(string $subject, array $params): string
    {
        try {
            $str = $this->replaceTwigSyntax($subject);
            $rendered = $this->sandbox->render($str, $params, strictVariables: true);

            // Subjects are single-line; collapse any accidental newlines.
            return trim(preg_replace('/\s*\R\s*/', ' ', $rendered));
        } catch (\Throwable $e) {
            throw new \RuntimeException($this->buildFriendlyTemplateErrorMessage($e), 0, $e);
        }
    }

    /**
     * Check a template's body and subject against the template sandbox, without sample data.
     *
     * Finds disallowed tags, filters, functions, tests and method calls such as setters (see
     * {@see TemplateSandbox::validate()}). Other access to data depends on the data and is
     * checked while rendering. Syntax errors are not reported here; preview and rendering do.
     *
     * @return string|null Friendly message for the first violation, null when the template is allowed
     */
    public function findSandboxViolation(Template $template): ?string
    {
        try {
            $text = $this->resolveTemplateIncludes(
                (string) $template->getText(),
                $template->getTemplateType()?->getName(),
                locale: $template->getLocale(),
            );
        } catch (\RuntimeException) {
            // Broken includes are reported by preview and rendering; included templates are checked on their own.
            $text = (string) $template->getText();
        }

        foreach ([$text, (string) $template->getSubject()] as $source) {
            try {
                $this->sandbox->validate($this->replaceTwigSyntax($source));
            } catch (SecurityError $e) {
                return $this->buildFriendlyTemplateErrorMessage($e);
            } catch (Error) {
                // Syntax errors stay as tolerant as before; preview and rendering report them.
            }
        }

        return null;
    }

    /**
     * Build a short, user-friendly template error message without stack traces.
     */
    private function buildFriendlyTemplateErrorMessage(\Throwable $e): string
    {
        for ($cause = $e; null !== $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof SecurityError) {
                return $this->buildSandboxErrorMessage($cause);
            }
        }

        $message = trim($e->getMessage());

        if (preg_match('/Neither the property "([^"]+)".*?class "([^"]+)"/i', $message, $matches)) {
            $property = $matches[1];
            $class = $matches[2];

            return $this->translator->trans('templates.preview.render.error.property', [
                '%property%' => $property,
                '%class%' => $class,
            ]);
        }

        if (preg_match('/Variable "([^"]+)" does not exist/i', $message, $matches)) {
            return $this->translator->trans('templates.preview.render.error.variable', [
                '%variable%' => $matches[1],
            ]);
        }

        if (preg_match('/Unknown "([^"]+)" filter/i', $message, $matches)) {
            return $this->translator->trans('templates.preview.render.error.filter', [
                '%filter%' => $matches[1],
            ]);
        }

        if (preg_match('/Unknown "([^"]+)" function/i', $message, $matches)) {
            return $this->translator->trans('templates.preview.render.error.function', [
                '%function%' => $matches[1],
            ]);
        }

        if (preg_match('/Unexpected token|SyntaxError|Unable to parse/i', $message)) {
            return $this->translator->trans('templates.preview.render.error.syntax');
        }

        $generic = $this->translator->trans('templates.preview.render.error.generic');
        if ('' !== $message) {
            return $generic.' Details: '.$message;
        }

        return $generic;
    }

    /** Name what the template sandbox rejected, without exposing internal class names. */
    private function buildSandboxErrorMessage(SecurityError $e): string
    {
        [$key, $name] = match (true) {
            $e instanceof SecurityNotAllowedTagError => ['tag', $e->getTagName()],
            $e instanceof SecurityNotAllowedFilterError => ['filter', $e->getFilterName()],
            $e instanceof SecurityNotAllowedFunctionError => ['function', $e->getFunctionName()],
            $e instanceof SecurityNotAllowedTestError => ['test', $e->getTestName()],
            $e instanceof SecurityNotAllowedMethodError => ['method', $e->getMethodName()],
            $e instanceof SecurityNotAllowedPropertyError => ['property', $e->getPropertyName()],
            default => ['generic', ''],
        };

        return $this->translator->trans('templates.preview.render.error.sandbox.'.$key, ['%name%' => $name]);
    }

    /**
     * Default definitions for operations report templates.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getOperationsTemplateDefinitions(): array
    {
        return [
            [
                'file' => 'report_housekeeping_day.html.twig',
                'name' => 'templates.operations.housekeeping_day',
                'isDefault' => true,
                'params' => ['orientation' => 'L'],
            ],
            [
                'file' => 'report_housekeeping_week.html.twig',
                'name' => 'templates.operations.housekeeping_week',
                'params' => ['orientation' => 'L'],
            ],
            ['file' => 'report_housekeeping_summary.html.twig'],
            [
                'file' => 'report_frontdesk_checklist.html.twig',
                'name' => 'templates.operations.frontdesk_checklist',
            ],
            [
                'file' => 'report_meals_checklist.html.twig',
                'name' => 'templates.operations.meals_checklist',
            ],
            [
                'file' => 'report_management_monthly_summary.html.twig',
                'name' => 'templates.operations.management_monthly_summary',
            ],
            [
                'file' => 'report_tourist_tax_monthly.html.twig',
                'name' => 'templates.operations.tourist_tax_monthly',
            ],
        ];
    }

    /**
     * Default definitions for registration templates.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getRegistrationTemplateDefinitions(): array
    {
        return [
            [
                'file' => 'report_registration_form.html.twig',
                'isDefault' => true,
            ],
        ];
    }

    /**
     * Import templates from a remote base URL.
     *
     * @param array<int, array<string, mixed>> $entries
     */
    public function importTemplates(TemplateType $type, array $entries, string $baseUrl): int
    {
        $client = \Symfony\Component\HttpClient\HttpClient::create();
        $imported = 0;

        foreach ($entries as $entry) {
            $templateFile = $entry['file'];
            $response = $client->request('GET', $baseUrl.$templateFile);
            if (200 !== $response->getStatusCode()) {
                continue;
            }

            $content = $response->getContent();
            $templateName = $this->resolveTemplateName(
                $type->getName(),
                $entry['name'] ?? null
            );
            $template = $this->em->getRepository(Template::class)->findOneBy([
                'templateType' => $type,
                'name' => $templateName,
            ]);
            if ($template instanceof Template) {
                continue;
            }

            $template = new Template();
            $template->setParams($this->buildTemplateParams($entry['params'] ?? []));
            $template->setIsDefault(isset($entry['isDefault']) ? (bool) $entry['isDefault'] : false);
            $template->setName($templateName);
            $template->setTemplateType($type);
            $template->setText($content);

            $this->em->persist($template);
            ++$imported;
        }

        return $imported;
    }

    /**
     * Build template params by merging custom settings with defaults.
     *
     * @param array<string, mixed> $custom
     */
    public function buildTemplateParams(array $custom): string
    {
        $params = array_merge(self::DEFAULT_TEMPLATE_PARAMS, $custom);

        return json_encode($params, JSON_THROW_ON_ERROR);
    }

    /**
     * Parse template params from persisted JSON and merge with defaults.
     *
     * @return array<string, float|string>
     */
    public function parseTemplateParams(?string $rawParams): array
    {
        $params = self::DEFAULT_TEMPLATE_PARAMS;
        if (!is_string($rawParams) || '' === trim($rawParams)) {
            return $params;
        }

        $decoded = json_decode($rawParams, true);
        if (!is_array($decoded)) {
            return $params;
        }

        $format = strtoupper((string) ($decoded['format'] ?? 'A4'));
        $params['format'] = in_array($format, ['A4', 'A5', 'A6'], true) ? $format : 'A4';

        $orientation = strtoupper((string) ($decoded['orientation'] ?? $params['orientation']));
        $params['orientation'] = 'L' === $orientation ? 'L' : 'P';

        $params = array_merge($params, self::FORMAT_DEFAULT_MARGINS[$params['format']]);

        foreach (['marginLeft', 'marginRight', 'marginTop', 'marginBottom', 'marginHeader', 'marginFooter'] as $key) {
            if (array_key_exists($key, $decoded) && is_numeric($decoded[$key])) {
                $params[$key] = (float) $decoded[$key];
            }
        }

        return $params;
    }

    /**
     * Build template params JSON from request fields (new structured inputs + legacy JSON fallback).
     */
    public function buildTemplateParamsFromRequest(Request $request, string $id): string
    {
        $orientationField = 'params-orientation-'.$id;
        $hasStructuredInput = $request->request->has($orientationField);
        if ($hasStructuredInput) {
            $format = strtoupper((string) $request->request->get('params-format-'.$id, 'A4')); // NEU
            $structured = [
                'format' => in_array($format, ['A4', 'A5', 'A6'], true) ? $format : 'A4',
                'orientation' => strtoupper((string) $request->request->get($orientationField, 'P')),
            ];
            foreach (['marginLeft', 'marginRight', 'marginTop', 'marginBottom', 'marginHeader', 'marginFooter'] as $key) {
                $value = $request->request->get('params-'.$key.'-'.$id);
                if (is_numeric($value)) {
                    $structured[$key] = (float) $value;
                }
            }

            return $this->buildTemplateParams($structured);
        }

        $legacyRaw = $request->request->get('params-'.$id);
        if (is_string($legacyRaw) && '' !== trim($legacyRaw)) {
            return $this->buildTemplateParams($this->parseTemplateParams($legacyRaw));
        }

        return $this->buildTemplateParams([]);
    }

    /**
     * Resolve display name for a template.
     */
    public function resolveTemplateName(string $typeName, ?string $translationKey): string
    {
        if (null !== $translationKey) {
            return $this->translator->trans($translationKey);
        }

        return $this->translator->trans($typeName);
    }

    /**
     * @return list<Reservation> Empty when the session has no reservation selection.
     */
    public function getReferencedReservationsInSession(): array
    {
        $reservations = [];
        if ($this->requestStack->getSession()->has(ReservationService::SESSION_SELECTED_RESERVATIONS)) {
            $selectedReservationIds = $this->requestStack->getSession()->get(ReservationService::SESSION_SELECTED_RESERVATIONS);
            foreach ($selectedReservationIds as $id) {
                $reservations[] = $this->em->getReference(Reservation::class, $id);
            }
        }

        return $reservations;
    }

    /** @return list<Correspondence> */
    public function getCorrespondencesForAttachment(): array
    {
        $selectedReservationIds = $this->requestStack->getSession()->get(ReservationService::SESSION_SELECTED_RESERVATIONS);
        $correspondences = [];
        foreach ($selectedReservationIds as $reservationId) {
            $reservation = $this->em->getReference(Reservation::class, $reservationId);
            $cs = $reservation->getCorrespondences();
            if (count($cs) > 0) {
                $correspondences = array_merge($correspondences, $cs->toArray());
            }
        }

        return $correspondences;
    }

    public function makeCorespondenceOfInvoice(int|string $id, InvoiceService $is, ?string $binaryPayload = null, bool $isEInvoice = false): ?int
    {
        $invoice = $this->em->find(Invoice::class, $id);
        if (!$invoice instanceof Invoice) {
            return null;
        }
        $defaultTemlate = $this->resolveInvoiceTemplate($invoice);
        $templateOutput = '';
        if (null !== $defaultTemlate) {
            $templateOutput = $this->renderTemplate($defaultTemlate->getId(), $id);
        }

        $reservations = $this->getReferencedReservationsInSession();

        $fileId = 0;
        foreach ($reservations as $reservation) {
            $file = new FileCorrespondence();
            $fileName = $is->buildInvoiceExportFilename($invoice, $isEInvoice);
            $file->setFileName($fileName)
                 ->setName($fileName)
                 ->setText($templateOutput)
                 ->setTemplate($defaultTemlate)
                 ->setReservation($reservation);
            if (null !== $binaryPayload) {
                $file->setBinaryPayload($binaryPayload);
            }
            $this->em->persist($file);
            $this->em->flush();
            $fileId = $file->getId();
        }

        // return the last file id
        return $fileId;
    }

    /** @param iterable<Reservation> $reservations */
    public function addFileAsAttachment(int|string|null $cId, iterable $reservations): bool
    {
        $fileIds = [];

        foreach ($reservations as $reservation) {
            // save file ids in context of reservation id
            $fileIds[$reservation->getId()] = $cId;
        }

        $attachments = $this->requestStack->getSession()->get('templateAttachmentIds');
        $attachments[] = $fileIds;
        $this->requestStack->getSession()->set('templateAttachmentIds', $attachments);

        return true;
    }

    /**
     * Builds a mail attachment from a stored file correspondence.
     * Returns null when the record does not exist or is not a file correspondence.
     * An empty attachment group supplies false through reset(); retain its existing lookup behavior.
     */
    public function getMailAttachment(int|string|false|null $attachmentId): ?MailAttachment
    {
        $attachment = $this->em->getRepository(Correspondence::class)->find($attachmentId);
        if ($attachment instanceof FileCorrespondence) {
            $binaryPayload = $attachment->getBinaryPayload();
            $data = $binaryPayload ?: $this->getPDFOutput($attachment->getText(), $attachment->getName(), $attachment->getTemplate());

            return new MailAttachment($data, $attachment->getName().'.pdf', 'application/pdf');
        }

        return null;
    }

    public function getPDFOutput(string $input, string $name, Template $template): string
    {
        /*
         * Return the PDF bytes as a string. Controllers are responsible for
         * Symfony responses and headers:
         * - Content-Type: application/pdf
         * - inline: HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $filename)
         * - download: HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename)
         */
        $params = json_decode($template->getParams());
        $format = isset($params->format) ? strtoupper($params->format) : 'A4';
        $mpdf = $this->mpdfs->getMpdf($format);
        $mpdf->addPage(
            $params->orientation,
            '',
            '',
            '',
            '',
            $params->marginLeft,
            $params->marginRight,
            $params->marginTop,
            $params->marginBottom,
            $params->marginHeader,
            $params->marginFooter
        );

        $inputMapped = $this->placePageFramesFirst($this->prepareImagesForRendering($input));

        /*
         * mode
         * 0 - Use this (default) if the text you pass is a complete HTML page including head and body and style definitions.
         * 1 - Use this when you want to set a CSS stylesheet
         * 2 - Write HTML code without the <head> information. Does not need to be contained in <body>
         */
        $mpdf->WriteHTML($inputMapped, 0);

        return $mpdf->Output($name.'.pdf', 'S');
    }

    /**
     * Prepares the image sources of a template's HTML for mPDF rendering.
     *
     * Template (export) images — the only images a user can embed into a PDF template
     * (via the editor's image upload) — are inlined as base64 `data:` URIs read straight
     * from the configured export storage (@images.export.storage). This is
     * adapter-agnostic: it works whether the stored <img src> is a legacy local path
     * (/resources/images/export/foo.png) or an absolute S3 URL
     * (https://bucket/.../export/foo.png), and it decouples the PDF from *how* the file
     * is served — after a local→S3 migration the local upload directory is gone, so an
     * HTTP fetch of the old local path 404s even though the bytes now live in S3.
     * Reading by filename from Flysystem always finds them, in both storage modes. This
     * is what let us drop the internal http-only nginx host mPDF used to fetch from
     * (which only ever existed to dodge self-signed-certificate errors).
     *
     * Inlining is also what keeps uploaded images in the PDF at all: mPDF's asset fetcher
     * (PdfAssetFetcher) never reads local files and only reaches public web addresses. So
     * both forms a template can reference an image in are covered, an src attribute in
     * either quotes and a CSS url(), bare, quoted or with the &quot; of a style attribute.
     *
     * A missing/unreadable file leaves the original reference untouched (mPDF then simply
     * skips the broken image, as it always did for a missing file).
     */
    public function prepareImagesForRendering(string $input): string
    {
        $embedded = [];
        $dataUri = function (string $filename) use (&$embedded): ?string {
            $filename = rawurldecode($filename);
            if (!array_key_exists($filename, $embedded)) {
                $embedded[$filename] = $this->exportImageDataUri($filename);
            }

            return $embedded[$filename];
        };

        // Match a src that points at an export image, capturing the bare filename after
        // the last "/export/" segment (local path or S3 URL alike).
        $input = preg_replace_callback(
            '/src=(["\'])([^"\']*\/export\/([^"\'\/?]+)[^"\']*)\1/i',
            static fn (array $m): string => null === ($uri = $dataUri($m[3])) ? $m[0] : 'src='.$m[1].$uri.$m[1],
            $input
        ) ?? $input;

        // The same for a CSS url(); the empty alternative lets the closing quote match no quote.
        return preg_replace_callback(
            '/url\(\s*(&quot;|["\']|)([^"\'()\s]*\/export\/([^"\'()\/?&\s]+)[^"\'()\s]*?)\1\s*\)/i',
            static fn (array $m): string => null === ($uri = $dataUri($m[3])) ? $m[0] : 'url('.$m[1].$uri.$m[1].')',
            $input
        ) ?? $input;
    }

    /**
     * Reads an export image from the configured storage and returns it as a base64
     * `data:` URI, or null when the file cannot be read (missing/unreadable) so the
     * caller can leave the original src untouched.
     */
    private function exportImageDataUri(string $filename): ?string
    {
        try {
            if (!$this->exportStorage->fileExists($filename)) {
                return null;
            }
            $binary = $this->exportStorage->read($filename);
        } catch (FilesystemException) {
            return null;
        }

        $mime = match (strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            default => 'image/png',
        };

        return 'data:'.$mime.';base64,'.base64_encode($binary);
    }

    /**
     * Returns the default Template or null.
     *
     * @param Template[] $templates
     */
    public function getDefaultTemplate(array $templates): ?Template
    {
        // A language variant is never the default; the template it translates stays in charge.
        $templates = array_values(array_filter($templates, static fn (Template $template): bool => !$template->isVariant()));

        // find default template
        foreach ($templates as $template) {
            if ($template->getIsDefault()) {
                return $template;
            }
        }
        // if no default template is set, return the first one
        if (count($templates) > 0) {
            return $templates[0];
        }

        return null;
    }

    /**
     * The template to create an invoice with.
     *
     * A template bound to the invoice's payment means wins, so e.g. cash invoices get their own
     * layout without switching the selection by hand. Otherwise $preferred is used (the selection
     * made in the invoice settings), unless it is bound to another payment means itself - then
     * the default among the unbound templates takes over. Embedded (hidden) templates and language
     * variants are never picked by themselves. Null when no template fits: a template bound to
     * another payment means is never used as a fallback.
     */
    public function resolveInvoiceTemplate(Invoice $invoice, ?Template $preferred = null): ?Template
    {
        $templates = $this->loadInvoiceTemplates();

        $paymentMeans = $invoice->getPaymentMeans();
        if (null !== $paymentMeans) {
            $bound = array_values(array_filter(
                $templates,
                static fn (Template $t): bool => !$t->isHidden() && $t->getPaymentMeans() === $paymentMeans
            ));
            if ([] !== $bound) {
                return $this->getDefaultTemplate($bound);
            }
        }

        if ($preferred instanceof Template && !$preferred->isHidden() && null === $preferred->getPaymentMeans()) {
            return $preferred;
        }

        return $this->getDefaultTemplate(array_values(array_filter(
            $templates,
            static fn (Template $t): bool => !$t->isHidden() && null === $t->getPaymentMeans()
        )));
    }

    /**
     * Whether saving (or deleting) $template would leave only invoice templates bound to a payment
     * means. Invoices without a payment means, or with one no template is bound to, would then
     * have no template at all. Embedded (hidden) templates and language variants count on neither
     * side, since they are never picked by themselves.
     */
    public function leavesNoUnboundInvoiceTemplate(Template $template, bool $deleting = false): bool
    {
        if ($template->isVariant()) {
            return false;
        }

        $templates = $this->loadInvoiceTemplates();
        if (!in_array($template, $templates, true)) {
            $templates[] = $template;
        }

        $hasBound = false;
        $hasUnbound = false;
        foreach ($templates as $t) {
            if (($deleting && $t === $template) || $t->isHidden() || $t->isVariant() || 'TEMPLATE_INVOICE_PDF' !== $t->getTemplateType()?->getName()) {
                continue;
            }
            if (null === $t->getPaymentMeans()) {
                $hasUnbound = true;
            } else {
                $hasBound = true;
            }
        }

        return $hasBound && !$hasUnbound;
    }

    /**
     * Another invoice template already bound to the same payment means, if any. Only one may
     * be, or it would be left to chance which of them is used.
     */
    public function findPaymentMeansConflict(Template $template): ?Template
    {
        $paymentMeans = $template->getPaymentMeans();
        if (null === $paymentMeans || $template->isHidden()) {
            return null;
        }

        foreach ($this->loadInvoiceTemplates() as $other) {
            if ($other !== $template && !$other->isHidden() && $other->getPaymentMeans() === $paymentMeans) {
                return $other;
            }
        }

        return null;
    }

    /**
     * @return Template[]
     */
    private function loadInvoiceTemplates(): array
    {
        /** @var TemplateRepository $repository */
        $repository = $this->em->getRepository(Template::class);

        return $repository->loadByTypeName(['TEMPLATE_INVOICE_PDF']);
    }

    public function getTemplateId(ManagerRegistry $doctrine, RequestStack $requestStack, string $typeName, string $sessionName): int
    {
        $templates = $doctrine->getManager()->getRepository(Template::class)->loadByTypeName([$typeName]);
        $defaultTemplate = $this->getDefaultTemplate($templates);
        $templateId = 0;
        if (null != $defaultTemplate) {
            $templateId = $defaultTemplate->getId();
        }

        return $requestStack->getSession()->get($sessionName, $templateId);
    }

    /**
     * Resolve template include spans by replacing them with the referenced template content.
     *
     * Matches: <span class="template-include" data-template-id="42">...</span>
     * Replaces the entire span with the referenced template's text content.
     *
     * Compatibility rules:
     * - TEMPLATE_FILE_PDF can be embedded into any template
     * - TEMPLATE_GENERAL_EMAIL can be embedded into any mail template
     * - Otherwise, only templates sharing the same base type are allowed
     *   (e.g. TEMPLATE_RESERVATION_PDF ↔ TEMPLATE_RESERVATION_EMAIL)
     *
     * @param string      $text         The template text to process
     * @param string|null $hostTypeName The template type name of the host template (for compatibility checks)
     * @param int         $depth        Current recursion depth
     * @param int[]       $visitedIds   IDs already resolved in this chain (cycle detection)
     * @param string|null $locale       Language of the host template: an embedded template contributes
     *                                  its variant in that language, else its own text
     */
    public function resolveTemplateIncludes(string $text, ?string $hostTypeName = null, int $depth = 0, array $visitedIds = [], ?string $locale = null): string
    {
        if ($depth >= self::MAX_INCLUDE_DEPTH) {
            return $text;
        }

        return preg_replace_callback(
            '/<span\b(?=[^>]*\bclass="[^"]*\btemplate-include\b[^"]*")(?=[^>]*\bdata-template-id="(\d+)")[^>]*>.*?<\/span>/is',
            function (array $matches) use ($hostTypeName, $depth, $visitedIds, $locale): string {
                $templateId = (int) $matches[1];

                if (in_array($templateId, $visitedIds, true)) {
                    throw new \RuntimeException($this->translator->trans('templates.include.error.circular', ['%id%' => $templateId]));
                }

                $included = $this->em->getRepository(Template::class)->find($templateId);
                if (!$included instanceof Template) {
                    throw new \RuntimeException($this->translator->trans('templates.include.error.notfound', ['%id%' => $templateId]));
                }

                $includedTypeName = $included->getTemplateType()?->getName() ?? '';
                if (null !== $hostTypeName && !$this->isTemplateIncludeCompatible($hostTypeName, $includedTypeName)) {
                    throw new \RuntimeException($this->translator->trans('templates.include.error.incompatible', ['%name%' => $included->getName(), '%type%' => $includedTypeName]));
                }

                $includedText = $included->variantFor($locale)->getText() ?? '';
                $visitedIds[] = $templateId;

                return $this->resolveTemplateIncludes($includedText, $hostTypeName, $depth + 1, $visitedIds, $locale);
            },
            $text
        ) ?? $text;
    }

    /**
     * Check if a template type is compatible for inclusion into a host template.
     *
     * TEMPLATE_FILE_PDF is always allowed. TEMPLATE_GENERAL_EMAIL is allowed in every mail
     * template: it is rendered without a reservation or invoice, so its text (a signature, say)
     * does not depend on the host. Otherwise the base type must match
     * (e.g. TEMPLATE_RESERVATION_PDF and TEMPLATE_RESERVATION_EMAIL share "RESERVATION").
     */
    public function isTemplateIncludeCompatible(string $hostTypeName, string $includedTypeName): bool
    {
        if ('TEMPLATE_FILE_PDF' === $includedTypeName) {
            return true;
        }

        if ('TEMPLATE_GENERAL_EMAIL' === $includedTypeName && str_ends_with($hostTypeName, '_EMAIL')) {
            return true;
        }

        return $this->extractTemplateBaseType($hostTypeName) === $this->extractTemplateBaseType($includedTypeName);
    }

    /**
     * Extract the base type from a template type name.
     * e.g. "TEMPLATE_RESERVATION_PDF" → "RESERVATION", "TEMPLATE_RESERVATION_EMAIL" → "RESERVATION".
     */
    private function extractTemplateBaseType(string $typeName): string
    {
        $name = preg_replace('/^TEMPLATE_/', '', $typeName);
        $name = preg_replace('/_(PDF|EMAIL)$/', '', $name);

        return $name;
    }

    /**
     * Return templates that can be embedded into a template of the given type.
     *
     * Variants are left out: an embedded template follows the language of its host by itself
     * (see resolveTemplateIncludes()). For the same reason a variant cannot embed the template it
     * translates, that would be embedding itself.
     *
     * @return Template[]
     */
    public function getEmbeddableTemplates(TemplateType $hostType, ?int $excludeTemplateId = null): array
    {
        $repository = $this->em->getRepository(Template::class);
        $excluded = null !== $excludeTemplateId ? $repository->find($excludeTemplateId) : null;
        $excludedId = ($excluded?->getBaseTemplate() ?? $excluded)?->getId();
        $allTemplates = $repository->findAll();
        $hostTypeName = $hostType->getName();
        $result = [];

        foreach ($allTemplates as $template) {
            if ($template->isVariant() || (null !== $excludedId && $template->getId() === $excludedId)) {
                continue;
            }
            $includedTypeName = $template->getTemplateType()?->getName() ?? '';
            if ($this->isTemplateIncludeCompatible($hostTypeName, $includedTypeName)) {
                $result[] = $template;
            }
        }

        return $result;
    }

    private function replaceTwigSyntax(string $string): string
    {
        // Safety net: decode persisted visual style tokens, if any exist.
        $tStyle = $this->decodeTemplateStyleTokens($string);

        // First, convert editor-friendly loop/if data attributes to real Twig tags.
        $t0 = $this->replaceDataControlSyntax($tStyle);

        $t1 = str_replace('[[', '{{', $t0);
        $t2 = str_replace(']]', '}}', $t1);

        $t3 = str_replace('[%', '{%', $t2);
        $t4 = str_replace('%]', '%}', $t3);

        $t5 = str_replace('[#', '{#', $t4);
        $t6 = str_replace('#]', '#}', $t5);

        $t7 = $this->convertPageFrame($t6, 'footer', '<htmlpagefooter name="footer">', '</htmlpagefooter><sethtmlpagefooter name="footer" value="on" page="ALL"></sethtmlpagefooter>');

        return $this->convertPageFrame($t7, 'header', '<htmlpageheader name="header">', '</htmlpageheader><sethtmlpageheader name="header" value="on" show-this-page="1"></sethtmlpageheader>');
    }

    /**
     * Turns the editor's <div class="footer"> or <div class="header"> into mPDF's page footer or
     * header. The container ends at its own </div>, so columns built from nested <div>s stay in it.
     */
    private function convertPageFrame(string $html, string $class, string $open, string $close): string
    {
        $offset = 0;
        while (1 === preg_match('/<div class="'.$class.'">/i', $html, $start, PREG_OFFSET_CAPTURE, $offset)) {
            $from = $start[0][1];
            $contentFrom = $from + strlen($start[0][0]);
            $depth = 1;
            $position = $contentTo = $contentFrom;
            while ($depth > 0 && 1 === preg_match('#<(/?)div\b[^>]*>#i', $html, $tag, PREG_OFFSET_CAPTURE, $position)) {
                $depth += '' === $tag[1][0] ? 1 : -1;
                $contentTo = $tag[0][1];
                $position = $tag[0][1] + strlen($tag[0][0]);
            }
            if ($depth > 0) {
                break; // never closed: left as it is
            }
            $frame = $open.substr($html, $contentFrom, $contentTo - $contentFrom).$close;
            $html = substr($html, 0, $from).$frame.substr($html, $position);
            $offset = $from + strlen($frame);
        }

        return $html;
    }

    /**
     * mPDF switches a page header or footer on where it stands in the document: a footer at the
     * end of a template would only print on the last page. Moving them to the start of the body
     * puts them on every page, wherever the template has them.
     */
    private function placePageFramesFirst(string $html): string
    {
        $frames = '';
        $html = preg_replace_callback(
            '#<htmlpage(header|footer)\b[^>]*>[\s\S]*?</htmlpage\1>\s*<sethtmlpage\1\b[^>]*>\s*</sethtmlpage\1>#i',
            static function (array $match) use (&$frames): string {
                $frames .= $match[0];

                return '';
            },
            $html,
        ) ?? $html;
        if ('' === $frames) {
            return $html;
        }
        if (1 === preg_match('/<body\b[^>]*>/i', $html, $body, PREG_OFFSET_CAPTURE)) {
            $at = $body[0][1] + strlen($body[0][0]);

            return substr($html, 0, $at).$frames.substr($html, $at);
        }

        return $frames.$html;
    }

    /**
     * Decode visual editor style tokens back to raw <style> blocks.
     */
    private function decodeTemplateStyleTokens(string $html): string
    {
        return preg_replace_callback(
            '/<([a-zA-Z][\w:-]*)[^>]*\bdata-template-style=(["\'])(.*?)\2[^>]*>[\s\S]*?<\/\1>/i',
            static function (array $matches): string {
                $decoded = base64_decode($matches[3], true);
                if (false === $decoded || '' === trim($decoded)) {
                    return $matches[0];
                }

                return $decoded;
            },
            $html
        ) ?? $html;
    }

    /**
     * Converts data-attribute based control syntax to Twig blocks.
     *
     * Supported:
     * - data-repeat="collection" + data-repeat-as="item"
     * - optional: data-repeat-key="keyVar" for key/value loops
     * - data-if="condition"
     *
     * Example:
     * <tr data-repeat="reservations" data-repeat-as="reservation">...</tr>
     * =>
     * {% for reservation in reservations %}<tr>...</tr>{% endfor %}
     */
    private function replaceDataControlSyntax(string $string): string
    {
        $result = $string;
        $result = $this->replaceDataLoopBlocks($result);
        $result = $this->replaceDataIfBlocks($result);

        return $result;
    }

    /**
     * Converts elements with data-repeat attributes to Twig for-blocks.
     */
    private function replaceDataLoopBlocks(string $string): string
    {
        return $this->replaceControlBlocksByAttribute($string, 'data-repeat', function (string $tag, string $attributes, string $content): string {
            $collection = $this->extractAttributeValue($attributes, 'data-repeat');
            $item = $this->extractAttributeValue($attributes, 'data-repeat-as');
            $key = $this->extractAttributeValue($attributes, 'data-repeat-key');
            if (null === $collection || null === $item) {
                return '<'.$tag.$attributes.'>'.$content.'</'.$tag.'>';
            }

            $cleanAttributes = $this->stripControlAttributes($attributes, false);
            $openTag = '<'.$tag.('' !== $cleanAttributes ? ' '.$cleanAttributes : '').'>';
            $element = $openTag.$content.'</'.$tag.'>';

            $loopExpression = null !== $key
                ? $key.', '.$item.' in '.$collection
                : $item.' in '.$collection;

            return '{% for '.$loopExpression.' %}'."\n".$element."\n".'{% endfor %}';
        });
    }

    /**
     * Converts elements with data-if attributes to Twig if-blocks.
     */
    private function replaceDataIfBlocks(string $string): string
    {
        return $this->replaceControlBlocksByAttribute($string, 'data-if', function (string $tag, string $attributes, string $content): string {
            $condition = $this->extractAttributeValue($attributes, 'data-if');
            if (null === $condition) {
                return '<'.$tag.$attributes.'>'.$content.'</'.$tag.'>';
            }

            $cleanAttributes = $this->stripControlAttributes($attributes);
            $openTag = '<'.$tag.('' !== $cleanAttributes ? ' '.$cleanAttributes : '').'>';
            $element = $openTag.$content.'</'.$tag.'>';

            return '{% if '.$condition.' %}'."\n".$element."\n".'{% endif %}';
        });
    }

    /**
     * Replaces blocks containing the given attribute while keeping balanced tag structure.
     *
     * This avoids broken replacements for nested elements of the same tag
     * (e.g. <span data-repeat>...<span>...</span>...</span>).
     *
     * @param callable(string, string, string): string $builder
     */
    private function replaceControlBlocksByAttribute(string $html, string $attributeName, callable $builder): string
    {
        $openPattern = '/<([a-zA-Z][\w:-]*)([^>]*\s'.preg_quote($attributeName, '/').'=(["\']).*?\3[^>]*)>/i';
        $offset = 0;
        $result = '';
        $length = strlen($html);

        while ($offset < $length && preg_match($openPattern, $html, $matches, PREG_OFFSET_CAPTURE, $offset)) {
            $fullMatch = $matches[0][0];
            $openStart = $matches[0][1];
            $openEnd = $openStart + strlen($fullMatch);
            $tag = $matches[1][0];
            $attributes = $matches[2][0];

            $closing = $this->findMatchingClosingTag($html, $tag, $openEnd);
            if (null === $closing) {
                break;
            }

            $closeStart = $closing['closeStart'];
            $closeEnd = $closing['closeEnd'];
            $innerHtml = substr($html, $openEnd, $closeStart - $openEnd);
            $innerHtml = $this->replaceControlBlocksByAttribute($innerHtml, $attributeName, $builder);

            $result .= substr($html, $offset, $openStart - $offset);
            $result .= $builder($tag, $attributes, $innerHtml);

            $offset = $closeEnd;
        }

        if ($offset < $length) {
            $result .= substr($html, $offset);
        }

        return $result;
    }

    /**
     * Find matching closing tag position for a specific opening tag.
     *
     * @return array{closeStart:int, closeEnd:int}|null
     */
    private function findMatchingClosingTag(string $html, string $tag, int $offset): ?array
    {
        $pattern = '/<\/?'.preg_quote($tag, '/').'\b[^>]*>/i';
        $depth = 1;

        while (preg_match($pattern, $html, $matches, PREG_OFFSET_CAPTURE, $offset)) {
            $token = $matches[0][0];
            $start = $matches[0][1];
            $end = $start + strlen($token);

            if (str_starts_with($token, '</') || str_starts_with($token, '</'.strtoupper($tag))) {
                --$depth;
                if (0 === $depth) {
                    return ['closeStart' => $start, 'closeEnd' => $end];
                }
            } else {
                ++$depth;
            }

            $offset = $end;
        }

        return null;
    }

    /**
     * Extracts an attribute value from a raw HTML attribute string.
     */
    private function extractAttributeValue(string $attributes, string $attributeName): ?string
    {
        $pattern = '/\b'.preg_quote($attributeName, '/').'=(["\'])(.*?)\1/i';
        if (1 !== preg_match($pattern, $attributes, $matches)) {
            return null;
        }

        $value = trim(html_entity_decode($matches[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return '' === $value ? null : $value;
    }

    /**
     * Removes internal control attributes from an element attribute string.
     */
    private function stripControlAttributes(string $attributes, bool $removeIf = true): string
    {
        $cleaned = $attributes;
        $cleaned = preg_replace('/\s*\bdata-repeat=(["\']).*?\1/i', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\s*\bdata-repeat-as=(["\']).*?\1/i', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\s*\bdata-repeat-key=(["\']).*?\1/i', '', $cleaned) ?? $cleaned;
        if ($removeIf) {
            $cleaned = preg_replace('/\s*\bdata-if=(["\']).*?\1/i', '', $cleaned) ?? $cleaned;
        }
        $cleaned = preg_replace('/\s+/', ' ', $cleaned) ?? $cleaned;

        return trim($cleaned);
    }
}
