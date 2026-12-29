<?php

declare(strict_types=1);

namespace App\Tests\Unit\TemplateSandbox;

use App\Entity\Reservation;
use App\Entity\User;
use App\Service\TemplateSandbox\TemplateSandbox;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Error\Error;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;
use Twig\Sandbox\SecurityError;
use Twig\Sandbox\SecurityNotAllowedFilterError;
use Twig\Sandbox\SecurityNotAllowedFunctionError;
use Twig\Sandbox\SecurityNotAllowedMethodError;
use Twig\Sandbox\SecurityNotAllowedTagError;
use Twig\Sandbox\SecurityNotAllowedTestError;

/** Verify that user-authored template text cannot leave the template sandbox. */
final class TemplateSandboxTest extends TestCase
{
    /** @param class-string<Error> $expected */
    #[DataProvider('blockedTemplates')]
    public function testDangerousTemplateFeaturesAreRejected(string $source, string $expected): void
    {
        $reservation = new Reservation();
        $reservation->setRemark('unchanged');

        try {
            $this->createSandbox()->render($source, ['r' => $reservation, 'u' => new User(), 'items' => ['probe'], 'list' => new ArrayCollection([$reservation, new User()])]);
            self::fail('The sandbox must reject: '.$source);
        } catch (Error $e) {
            self::assertInstanceOf($expected, $e);
        }

        self::assertSame('unchanged', $reservation->getRemark());
    }

    /** @return iterable<string, array{string, class-string<Error>}> */
    public static function blockedTemplates(): iterable
    {
        // PHP callables: Twig only accepts arrow functions inside a sandbox. strtoupper is a
        // harmless stand-in for system/passthru.
        foreach (['map', 'filter', 'sort', 'find'] as $filter) {
            yield 'PHP function via '.$filter => ["{{ items|$filter('strtoupper')|join }}", RuntimeError::class];
        }
        yield 'PHP function via reduce' => ["{{ items|reduce('strtoupper') }}", RuntimeError::class];
        yield 'invoke filter' => ["{{ 'strtoupper'|invoke('x') }}", SecurityNotAllowedFilterError::class];

        // Other templates, files and constants.
        foreach (["{% include 'base.html.twig' %}", "{% extends 'base.html.twig' %}", "{% embed 'base.html.twig' %}{% endembed %}", "{% use 'base.html.twig' %}", '{% import _self as m %}', '{% macro m() %}{% endmacro %}', '{% trans %}x{% endtrans %}'] as $tag) {
            yield 'tag '.$tag => [$tag, SecurityNotAllowedTagError::class];
        }
        yield 'include function' => ["{{ include('base.html.twig') }}", SecurityNotAllowedFunctionError::class];
        yield 'source function' => ["{{ source('base.html.twig') }}", SecurityNotAllowedFunctionError::class];
        yield 'constant function' => ["{{ constant('PHP_VERSION') }}", SecurityNotAllowedFunctionError::class];
        yield 'constant test' => ["{{ 1 is constant('PHP_INT_SIZE') }}", SecurityNotAllowedTestError::class];
        yield 'attribute function' => ["{{ attribute(r, 'setRemark', ['changed']) }}", SecurityNotAllowedFunctionError::class];

        // Features of the application environment do not exist in the sandbox at all.
        yield 'file excerpt filter' => ["{{ '/etc/passwd'|file_excerpt(1) }}", SyntaxError::class];
        yield 'controller rendering' => ["{{ render(controller('App\\\\Controller\\\\DashboardController::indexAction')) }}", SyntaxError::class];

        // Data access: read-only, no accounts.
        yield 'entity setter' => ["{{ r.setRemark('changed') }}", SecurityNotAllowedMethodError::class];
        yield 'password hash' => ['{{ u.password }}', SecurityError::class];
        yield 'password getter' => ['{{ u.getPassword() }}', SecurityNotAllowedMethodError::class];

        // An entry taken from a collection by its number follows the same rules.
        yield 'setter of a collection entry' => ["{{ list[0].setRemark('changed') }}", SecurityNotAllowedMethodError::class];
        yield 'password hash of a collection entry' => ['{{ list[1].password }}', SecurityError::class];
        yield 'printing an account from a collection' => ['{{ list[1] }}', RuntimeError::class];
        yield 'collection internals' => ['{{ list.elements }}', SecurityError::class];
    }

    public function testTemplatesKeepTheirEverydayFeatures(): void
    {
        $reservation = new Reservation();
        $reservation->setRemark('<b>Late arrival</b>');
        $source = <<<'TWIG'
            {% set total = 0 %}{% for value in values|filter(v => v > 1)|sort((a, b) => b <=> a) %}{% set total = total + value %}{{ value }},{% endfor %}
            {{ total }}|{{ r.remark }}|{{ r.remark|raw }}|{{ day|date('Y-m-d') }}|{{ day.format('d.m.') }}
            {% if list.count == 1 %}{{ list.first.remark|striptags|upper }}{% endif %}|{{ 'greeting'|trans }}|{{ app.request.locale }}
            TWIG;

        $output = $this->createSandbox()->render($source, [
            'values' => [1, 3, 2],
            'r' => $reservation,
            'day' => new \DateTimeImmutable('2026-03-01'),
            'list' => new ArrayCollection([$reservation]),
        ]);

        self::assertSame(
            "3,2,5|&lt;b&gt;Late arrival&lt;/b&gt;|<b>Late arrival</b>|2026-03-01|01.03.\nLATE ARRIVAL|translated:greeting|de",
            trim($output),
        );
    }

    public function testCollectionEntriesAreReadByTheirNumber(): void
    {
        $reservation = new Reservation();
        $reservation->setRemark('Late arrival');

        self::assertSame('Late arrival|Late arrival|none', $this->createSandbox()->render(
            "{{ list[0].remark }}|{{ list.0.remark }}|{{ list[1] is defined ? 'more' : 'none' }}",
            ['list' => new ArrayCollection([$reservation])],
            strictVariables: true,
        ));
    }

    public function testValidationReportsDisallowedFeaturesWithoutData(): void
    {
        $sandbox = $this->createSandbox();
        $sandbox->validate('{{ reservation.remark|upper }}');

        $this->expectException(SecurityError::class);
        $sandbox->validate("{{ source('base.html.twig') }}");
    }

    /** Found without data, also where the check never gets to: in branches, loops and arrow functions. */
    #[DataProvider('disallowedMethodCalls')]
    public function testValidationReportsMethodCallsNoObjectAllows(string $source, string $method): void
    {
        try {
            $this->createSandbox()->validate($source);
            self::fail('The validation must report: '.$source);
        } catch (SecurityNotAllowedMethodError $e) {
            self::assertSame($method, $e->getMethodName());
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function disallowedMethodCalls(): iterable
    {
        yield 'output' => ["{{ r.startDate.modify('+1 day')|date('d.m.Y') }}", 'modify'];
        yield 'branch' => ["{% if r.persons > 2 %}{{ r.setRemark('x') }}{% endif %}", 'setRemark'];
        yield 'loop' => ["{% for p in positions %}{{ p.startDate.sub(p.x) }}{% endfor %}", 'sub'];
        yield 'arrow function' => ["{{ positions|map(p => p.startDate.modify('+1 day'))|length }}", 'modify'];
        yield 'null-safe' => ["{{ r?.setRemark('x') }}", 'setRemark'];
    }

    public function testValidationAcceptsReadingCalls(): void
    {
        $this->createSandbox()->validate(
            "{{ r.startDate.diff(r.endDate).days }}{{ r.startDate.format('d.m.') }}{{ r.getRemark() }}{{ r.remark() }}{{ r.countForCategory(c) }}{{ r.customers.first().lastname }}"
        );

        $this->addToAssertionCount(1);
    }

    public function testNightsCanBeCountedFromTwoDates(): void
    {
        $reservation = new Reservation();
        $reservation->setStartDate(new \DateTime('2026-12-01'));
        $reservation->setEndDate(new \DateTime('2026-12-04'));

        $output = $this->createSandbox()->render(
            "{{ r.startDate.diff(r.endDate).days }}|{{ r.startDate.diff(r.endDate).format('%a') }}",
            ['r' => $reservation],
            strictVariables: true,
        );

        self::assertSame('3|3', $output);
    }

    public function testStrictVariablesApplyPerRenderAndRestoreTheDefault(): void
    {
        $sandbox = $this->createSandbox();

        self::assertSame('', $sandbox->render('{{ missing }}'));
        try {
            $sandbox->render('{{ missing }}', strictVariables: true);
            self::fail('Unknown variables must fail in strict mode.');
        } catch (RuntimeError) {
        }

        self::assertFalse($sandbox->isStrictVariables());
    }

    public function testSignedInUserIsAvailableAsAppUser(): void
    {
        $source = "{{ app.user.firstname }} {{ app.user.lastname }}|{{ app.user.email }}|{{ app.user.lastAction|date('Y-m-d H:i') }}|{{ app.user.firstName }}";

        $output = $this->createSandbox($this->createUser())->render($source, strictVariables: true);

        self::assertSame('Anna Berger|anna@example.org|2026-12-14 09:30|Anna', $output);
    }

    /** The account behind app.user stays out of reach: only name, email and last action are copied. */
    #[DataProvider('accountInternals')]
    public function testAppUserExposesNoAccountInternals(string $source): void
    {
        $this->expectException(RuntimeError::class);

        $this->createSandbox($this->createUser())->render($source, strictVariables: true);
    }

    /** @return iterable<string, array{string}> */
    public static function accountInternals(): iterable
    {
        foreach (['password', 'username', 'userIdentifier', 'roles', 'oidcSubject', 'id'] as $field) {
            yield $field => ['{{ app.user.'.$field.' }}'];
        }
    }

    public function testAppUserIsNullWithoutSignedInUser(): void
    {
        $source = "{{ app.user is null ? 'none' : 'user' }}|{{ app.user.firstname|default('-') }}";

        self::assertSame('none|-', $this->createSandbox()->render($source, strictVariables: true));
        self::assertSame('none|-', $this->createSandbox(security: $this->createStub(Security::class))->render($source, strictVariables: true));
    }

    private function createUser(): User
    {
        $user = new User();
        $user->setUsername('aberger');
        $user->setPassword('$2y$13$hash');
        $user->setFirstname('Anna');
        $user->setLastname('Berger');
        $user->setEmail('anna@example.org');
        $user->setLastAction(new \DateTimeImmutable('2026-12-14 09:30'));

        return $user;
    }

    private function createSandbox(?User $user = null, ?Security $security = null): TemplateSandbox
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id): string => 'translated:'.$id);
        $translator->method('getLocale')->willReturn('de');

        if (null !== $user) {
            $security = $this->createStub(Security::class);
            $security->method('getUser')->willReturn($user);
        }

        return new TemplateSandbox($translator, security: $security);
    }
}
