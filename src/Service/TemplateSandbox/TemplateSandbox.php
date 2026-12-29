<?php

declare(strict_types=1);

namespace App\Service\TemplateSandbox;

use App\Dto\TemplateUser;
use App\Entity\User;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Error\Error;
use Twig\Error\SyntaxError;
use Twig\Extension\ExtensionInterface;
use Twig\Loader\ArrayLoader;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\GetAttrExpression;
use Twig\Node\Node;
use Twig\Sandbox\Sandbox;
use Twig\Sandbox\SecurityError;
use Twig\Sandbox\SecurityNotAllowedMethodError;
use Twig\Source;
use Twig\Template;

/**
 * Renders user-authored template text (editor syntax already converted to Twig).
 *
 * The text runs in a dedicated, always-sandboxed Twig environment instead of the application
 * environment: only the extensions passed here exist in it, and {@see TemplateSecurityPolicy}
 * decides which of their tags, filters, functions, methods and properties may run. Twig itself
 * then only accepts arrow functions in filters such as map/filter/sort/reduce, so template text
 * cannot reach PHP functions, files, other templates or application services.
 */
final class TemplateSandbox
{
    private readonly Environment $environment;
    private readonly Sandbox $sandbox;

    /**
     * @param iterable<ExtensionInterface> $extensions Application extensions whose allowed functions/filters templates use
     * @param string|false                 $cache      Compiled template cache directory, false to disable
     */
    public function __construct(
        private readonly TranslatorInterface $translator,
        iterable $extensions = [],
        private readonly bool $strictVariables = false,
        string|false $cache = false,
        bool $autoReload = false,
        private readonly ?LocaleSwitcher $localeSwitcher = null,
        private readonly ?Security $security = null,
    ) {
        $this->environment = new Environment(new ArrayLoader(), [
            'autoescape' => 'html',
            'strict_variables' => $strictVariables,
            'cache' => $cache,
            'auto_reload' => $autoReload,
        ]);
        $this->environment->addExtension(new TranslationExtension($translator));
        foreach ($extensions as $extension) {
            $this->environment->addExtension($extension);
        }

        $this->sandbox = new Sandbox($this->environment, new TemplateSecurityPolicy());
    }

    /**
     * @param array<string, mixed> $context
     * @param bool|null            $strictVariables Fail on unknown variables/attributes; null keeps the configured default
     *
     * @throws Error including Twig\Sandbox\SecurityError for anything the policy rejects
     */
    public function render(string $source, array $context = [], ?bool $strictVariables = null): string
    {
        $strict = $strictVariables ?? $this->strictVariables;
        $strict ? $this->environment->enableStrictVariables() : $this->environment->disableStrictVariables();

        try {
            return $this->sandbox->createTemplate($source)->render($context + $this->compatibilityContext());
        } finally {
            $this->strictVariables ? $this->environment->enableStrictVariables() : $this->environment->disableStrictVariables();
        }
    }

    /**
     * Check the source without real data.
     *
     * Twig checks a template's tags, filters, functions and tests right before it executes any
     * of it, so one render with an empty context finds every such violation. Without data, other
     * runtime errors are expected and ignored. Method calls no data object allows are found in the
     * source, also in branches and loops. Whether any other access is allowed depends on the data
     * and is only checked when the template is rendered for real.
     *
     * @throws SyntaxError
     * @throws SecurityError
     */
    public function validate(string $source): void
    {
        // Syntax errors surface here; the render below reuses the compiled template.
        $this->sandbox->createTemplate($source);

        try {
            $this->render($source, [], strictVariables: false);
        } catch (SecurityError $e) {
            throw $e;
        } catch (\Throwable) {
            // Missing data, not a sandbox violation.
        }

        $this->checkMethodCalls($this->environment->parse($this->environment->tokenize(new Source($source, 'template'))));
    }

    /** @throws SecurityNotAllowedMethodError for a call like date.modify(), which no object allows */
    private function checkMethodCalls(Node $node): void
    {
        if ($node instanceof GetAttrExpression && Template::METHOD_CALL === $node->getAttribute('type')) {
            $name = $node->getNode('attribute');
            $method = $name instanceof ConstantExpression ? (string) $name->getAttribute('value') : '';
            if (TemplateSecurityPolicy::isRejectedOnEveryObject($method)) {
                throw new SecurityNotAllowedMethodError(\sprintf('Calling "%s" method is not allowed.', $method), '', $method);
            }
        }

        foreach ($node as $child) {
            $this->checkMethodCalls($child);
        }
    }

    public function isStrictVariables(): bool
    {
        return $this->environment->isStrictVariables();
    }

    /**
     * Templates written for the application environment read the language from
     * app.request.locale and the signed-in user from app.user. Only plain data is kept:
     * the locale in the render language, and the user as {@see TemplateUser}, never the
     * account. app.user is null without a signed-in user, e.g. in automations run by cron
     * or triggered by an online booking.
     *
     * @return array{app: array{request: array{locale: string}, user: TemplateUser|null}}
     */
    private function compatibilityContext(): array
    {
        $locale = $this->localeSwitcher?->getLocale() ?? $this->translator->getLocale();
        $user = $this->security?->getUser();

        return ['app' => [
            'request' => ['locale' => $locale],
            'user' => $user instanceof User ? TemplateUser::fromUser($user) : null,
        ]];
    }
}
