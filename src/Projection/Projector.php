<?php

declare(strict_types=1);

namespace MonkeysLegion\Events\Projection;

use Closure;

/**
 * Applies events to one application-owned read model without dispatching them.
 */
final class Projector
{
    /** @var array<class-string, Closure> */
    private readonly array $handlers;

    /**
     * @param array<class-string, callable> $handlers One handler per exact event class.
     *        Each handler receives an instance of its configured class.
     */
    public function __construct(array $handlers)
    {
        $this->handlers = array_map(Closure::fromCallable(...), $handlers);
    }

    /**
     * Apply an event synchronously. Unmapped events are ignored; errors propagate.
     */
    public function apply(object $event): void
    {
        $handler = $this->handlers[$event::class] ?? null;
        if ($handler !== null) {
            $handler($event);
        }
    }

    /**
     * Apply events in iteration order, ignoring keys. Stops at the first failure
     * without undoing earlier writes. Transactions and checkpoints belong to the caller.
     *
     * @param iterable<object> $events
     */
    public function applyAll(iterable $events): void
    {
        foreach ($events as $event) {
            $this->apply($event);
        }
    }
}
