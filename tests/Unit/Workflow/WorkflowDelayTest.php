<?php

declare(strict_types=1);

namespace App\Tests\Unit\Workflow;

use App\Entity\Workflow;
use App\Workflow\WorkflowDelay;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WorkflowDelayTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, int}> */
    public static function configs(): iterable
    {
        yield 'missing' => [[], 0];
        yield 'none' => [['delayMinutes' => 0], 0];
        yield 'offered int' => [['delayMinutes' => 60], 60];
        // The form sends the select's value as a string
        yield 'offered string' => [['delayMinutes' => '1440'], 1440];
        yield 'not offered' => [['delayMinutes' => 45], 0];
        yield 'negative' => [['delayMinutes' => '-15'], 0];
        yield 'not a number' => [['delayMinutes' => 'soon'], 0];
        yield 'list' => [['delayMinutes' => [60]], 0];
    }

    /** @param array<string, mixed> $config */
    #[DataProvider('configs')]
    public function testFromConfigAcceptsOnlyTheOfferedDelays(array $config, int $expected): void
    {
        self::assertSame($expected, WorkflowDelay::fromConfig($config));

        $workflow = new Workflow();
        $workflow->setTriggerConfig($config);
        self::assertSame($expected, $workflow->getDelayMinutes());
    }

    public function testTheFieldOffersEveryDelayWithNoneAsDefault(): void
    {
        $field = WorkflowDelay::configSchema()[0];

        self::assertSame(WorkflowDelay::CONFIG_KEY, $field['key']);
        self::assertSame(0, $field['default']);
        self::assertSame(WorkflowDelay::MINUTES, array_column($field['options'], 'value'));
    }
}
