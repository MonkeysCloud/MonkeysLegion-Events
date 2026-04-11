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

use Psr\EventDispatcher\StoppableEventInterface;

/**
 * Base event class with stoppable propagation and correlation tracking.
 *
 * Uses PHP 8.4: property hooks, asymmetric visibility, new in initializer.
 */
class Event implements StoppableEventInterface
{
    /**
     * Whether propagation has been stopped.
     */
    private bool $propagationStopped = false;

    /**
     * Property hook — read-only access to propagation state.
     */
    public bool $isPropagationStopped {
        get => $this->propagationStopped;
    }

    /**
     * Auto-derived event name from class basename.
     */
    public string $name {
        get {
            $class = static::class;
            $pos   = strrpos($class, '\\');
            return $pos !== false ? substr($class, $pos + 1) : $class;
        }
    }

    /**
     * @param \DateTimeImmutable $timestamp     When the event was created.
     * @param string            $correlationId  UUID for request-scoped tracing.
     */
    public function __construct(
        public private(set) readonly \DateTimeImmutable $timestamp = new \DateTimeImmutable(),
        string $correlationId = '',
    ) {
        $this->correlationId = $correlationId !== '' ? $correlationId : bin2hex(random_bytes(16));
    }

    /**
     * Correlation ID for request-scoped event tracing.
     */
    public private(set) string $correlationId;

    /**
     * Stop further listener propagation.
     */
    public function stopPropagation(): void
    {
        $this->propagationStopped = true;
    }

    /**
     * PSR-14 StoppableEventInterface.
     */
    public function isPropagationStopped(): bool
    {
        return $this->propagationStopped;
    }
}
