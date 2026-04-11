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
 * In-memory event store — records dispatched events for replay, testing, and debugging.
 *
 * NOVEL: Event sourcing primitive not available in Laravel or Symfony event systems.
 *
 * Uses PHP 8.4: property hooks.
 */
final class EventStore implements EventStoreInterface
{
    /** @var list<object> */
    private array $events = [];

    /**
     * Number of recorded events via property hook.
     */
    public int $size {
        get => count($this->events);
    }

    public function record(object $event): void
    {
        $this->events[] = $event;
    }

    public function all(): array
    {
        return $this->events;
    }

    public function ofType(string $eventClass): array
    {
        return array_values(
            array_filter($this->events, static fn(object $e): bool => $e instanceof $eventClass),
        );
    }

    public function replay(EventDispatcherInterface $dispatcher): void
    {
        foreach ($this->events as $event) {
            $dispatcher->dispatch($event);
        }
    }

    public function count(): int
    {
        return count($this->events);
    }

    public function clear(): void
    {
        $this->events = [];
    }
}
