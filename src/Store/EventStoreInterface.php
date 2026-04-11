<?php

declare(strict_types=1);

/**
 * MonkeysLegion Events v2
 *
 * @package   MonkeysLegion\Events\Store
 * @author    MonkeysCloud <jorge@monkeyscloud.com>
 * @license   MIT
 *
 * @requires  PHP 8.4
 */

namespace MonkeysLegion\Events\Store;

use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Interface for swappable event store implementations.
 */
interface EventStoreInterface
{
    /**
     * Record a dispatched event.
     */
    public function record(object $event): void;

    /**
     * Get all recorded events.
     *
     * @return list<object>
     */
    public function all(): array;

    /**
     * Get recorded events filtered by class name.
     *
     * @return list<object>
     */
    public function ofType(string $eventClass): array;

    /**
     * Replay all recorded events through a dispatcher.
     */
    public function replay(EventDispatcherInterface $dispatcher): void;

    /**
     * Get the count of recorded events.
     */
    public function count(): int;

    /**
     * Clear all recorded events.
     */
    public function clear(): void;
}
