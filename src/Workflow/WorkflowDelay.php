<?php

declare(strict_types=1);

namespace App\Workflow;

/**
 * How long an event-driven workflow waits before it runs, chosen with its trigger.
 *
 * Config (part of the workflow's triggerConfig):
 *   delayMinutes int – one of MINUTES; 0 or missing runs at once, as before this existed
 *
 * A delayed run is kept as WorkflowPendingRun and carried out by the cron command
 * workflow:process-scheduled, so it runs at its first pass after the delay: up to 15 minutes
 * later. Its conditions are checked only then.
 */
final class WorkflowDelay
{
    public const CONFIG_KEY = 'delayMinutes';

    /** The delays offered, in minutes */
    public const MINUTES = [0, 15, 30, 60, 120, 360, 720, 1440];

    /**
     * The delay of a workflow in minutes; a value not offered counts as none.
     *
     * @param array<string, mixed> $config a workflow's triggerConfig
     */
    public static function fromConfig(array $config): int
    {
        $minutes = $config[self::CONFIG_KEY] ?? 0;
        if (!is_int($minutes) && !(is_string($minutes) && ctype_digit($minutes))) {
            return 0;
        }

        return in_array((int) $minutes, self::MINUTES, true) ? (int) $minutes : 0;
    }

    /**
     * The field every event-driven trigger offers after its own (WorkflowController).
     *
     * @return list<array<string, mixed>>
     */
    public static function configSchema(): array
    {
        return [[
            'key' => self::CONFIG_KEY,
            'type' => 'select',
            'label' => 'workflow.trigger.delay',
            'help' => 'workflow.trigger.delay_help',
            'default' => 0,
            'options' => array_map(
                static fn (int $minutes): array => ['value' => $minutes, 'label' => 'workflow.trigger.delay.'.$minutes],
                self::MINUTES,
            ),
        ]];
    }
}
