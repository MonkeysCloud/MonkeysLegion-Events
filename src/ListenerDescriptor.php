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
 * Value object describing a registered listener.
 *
 * Uses PHP 8.4: asymmetric visibility, property hooks, new in initializer.
 */
final class ListenerDescriptor
{
    /** @var int Consecutive failure count for circuit breaker. */
    private int $failureCount = 0;

    /** @var bool Whether the listener is disabled by circuit breaker. */
    private bool $circuitOpen = false;

    /** @var \DateTimeImmutable|null When the circuit was opened. */
    private ?\DateTimeImmutable $circuitOpenedAt = null;

    /**
     * Whether the circuit breaker has tripped.
     */
    public bool $isCircuitOpen {
        get => $this->circuitOpen;
    }

    /**
     * @param callable            $listener          The listener callable.
     * @param string              $eventClass        FQCN of the event to listen for.
     * @param int                 $priority          Higher = runs first.
     * @param bool                $once              Remove after first invocation.
     * @param string|null         $conditionMethod   Method name on listener for conditional check.
     * @param int                 $circuitThreshold  Failures before circuit trips.
     * @param int                 $circuitResetTime  Seconds before circuit attempts reset.
     * @param \DateTimeImmutable  $registeredAt      When the listener was registered.
     * @param int                 $id                Unique ID assigned by ListenerProvider (-1 for unmanaged).
     * @param int                 $sequence          Registration sequence for stable FIFO ordering.
     */
    public function __construct(
        /** @var callable */
        public private(set) readonly mixed $listener,
        public private(set) readonly string $eventClass,
        public private(set) readonly int $priority = 0,
        public private(set) readonly bool $once = false,
        public private(set) readonly ?string $conditionMethod = null,
        public private(set) readonly int $circuitThreshold = 5,
        public private(set) readonly int $circuitResetTime = 60,
        public private(set) readonly \DateTimeImmutable $registeredAt = new \DateTimeImmutable(),
        public private(set) readonly int $id = -1,
        public private(set) readonly int $sequence = 0,
    ) {}

    /**
     * Record a failure for circuit breaker logic.
     */
    public function recordFailure(): void
    {
        $this->failureCount++;

        if ($this->failureCount >= $this->circuitThreshold) {
            $this->circuitOpen    = true;
            $this->circuitOpenedAt = new \DateTimeImmutable();
        }
    }

    /**
     * Record a success — resets failure count.
     */
    public function recordSuccess(): void
    {
        $this->failureCount = 0;
        $this->circuitOpen  = false;
        $this->circuitOpenedAt = null;
    }

    /**
     * Check if circuit should attempt a reset (half-open state).
     */
    public function shouldAttemptReset(): bool
    {
        if (!$this->circuitOpen || $this->circuitOpenedAt === null) {
            return false;
        }

        $elapsed = time() - $this->circuitOpenedAt->getTimestamp();

        return $elapsed >= $this->circuitResetTime;
    }

    /**
     * Get the current failure count.
     */
    public function getFailureCount(): int
    {
        return $this->failureCount;
    }
}
