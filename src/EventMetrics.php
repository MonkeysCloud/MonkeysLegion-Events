<?php

declare(strict_types=1);

/**
 * MonkeysLegion Events v2
 *
 * @package   MonkeysLegion\Events
 * @author    MonkeysCloud <jorge@monkeyscloud.com>
 * @license   MIT
 *
 * @requires  PHP 8.4
 */

namespace MonkeysLegion\Events;

/**
 * Per-event-class dispatch metrics with timing and count tracking.
 *
 * Uses PHP 8.4: property hooks for computed averages.
 */
final class EventMetrics
{
    /** @var array<string, int> Dispatch count per event class. */
    private array $counts = [];

    /** @var array<string, float> Total duration per event class (ms). */
    private array $durations = [];

    /** @var int Total dispatches across all events. */
    public int $totalCount {
        get => array_sum($this->counts);
    }

    /** @var float Total duration across all events (ms). */
    public float $totalDuration {
        get => array_sum($this->durations);
    }

    /**
     * Record a dispatch for an event class.
     */
    public function record(string $eventClass, float $durationMs): void
    {
        $this->counts[$eventClass]    = ($this->counts[$eventClass] ?? 0) + 1;
        $this->durations[$eventClass] = ($this->durations[$eventClass] ?? 0.0) + $durationMs;
    }

    /**
     * Get dispatch count for a specific event class.
     */
    public function countFor(string $eventClass): int
    {
        return $this->counts[$eventClass] ?? 0;
    }

    /**
     * Get average dispatch duration for a specific event class (ms).
     */
    public function averageFor(string $eventClass): float
    {
        $count = $this->counts[$eventClass] ?? 0;

        if ($count === 0) {
            return 0.0;
        }

        return ($this->durations[$eventClass] ?? 0.0) / $count;
    }

    /**
     * Get all recorded metrics as an array.
     *
     * @return array<string, array{count: int, total_ms: float, avg_ms: float}>
     */
    public function toArray(): array
    {
        $result = [];

        foreach ($this->counts as $class => $count) {
            $result[$class] = [
                'count'    => $count,
                'total_ms' => round($this->durations[$class] ?? 0.0, 3),
                'avg_ms'   => round($this->averageFor($class), 3),
            ];
        }

        return $result;
    }

    /**
     * Reset all metrics.
     */
    public function reset(): void
    {
        $this->counts    = [];
        $this->durations = [];
    }
}
