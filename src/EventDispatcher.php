<?php

declare(strict_types=1);

namespace MonkeysLegion\Events;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;

final class EventDispatcher implements EventDispatcherInterface
{
    public function __construct(private ListenerProviderInterface $provider) {}

    public function dispatch(object $event, ...$params): object
    {
        /** @var iterable|object $listeners */
        $listeners = $this->provider->getListenersForEvent($event);
        if (!is_iterable($listeners)) {
            throw new \InvalidArgumentException('Listeners must be iterable');
        }
        foreach ($listeners as $listener) {
            $listener($event, ...$params);
        }
        return $event;
    }
}
