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
 * Immutable result from dispatching an event.
 *
 * Uses PHP 8.4: asymmetric visibility, property hooks.
 */
final readonly class DispatchResult
{
    /**
     * @param object   $event            The dispatched event.
     * @param int      $listenersInvoked Number of listeners that ran.
     * @param float    $durationMs       Total dispatch time in milliseconds.
     * @param bool     $stopped          Whether propagation was stopped.
     * @param string[] $errors           Any listener errors caught in safe mode.
     */
    public function __construct(
        public object $event,
        public int $listenersInvoked = 0,
        public float $durationMs = 0.0,
        public bool $stopped = false,
        public array $errors = [],
    ) {}

    /**
     * Whether the dispatch completed without errors.
     */
    public function isClean(): bool
    {
        return $this->errors === [];
    }

    /**
     * Serialize to array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'event'             => $this->event::class,
            'listeners_invoked' => $this->listenersInvoked,
            'duration_ms'       => round($this->durationMs, 3),
            'stopped'           => $this->stopped,
            'errors'            => $this->errors,
        ];
    }
}
