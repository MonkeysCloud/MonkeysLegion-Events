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

use MonkeysLegion\Events\Attribute\Listener;
use MonkeysLegion\Events\Attribute\ListenWhen;
use Psr\EventDispatcher\ListenerProviderInterface;

/**
 * Enhanced listener provider with priority, once, wildcard, subscribers,
 * attribute scanning, circuit breaker, and conditional listeners.
 *
 * Uses PHP 8.4: match expressions, property hooks.
 */
final class ListenerProvider implements ListenerProviderInterface
{
    /**
     * Registered listener descriptors keyed by event class.
     *
     * @var array<string, list<ListenerDescriptor>>
     */
    private array $listeners = [];

    /**
     * Wildcard listeners keyed by pattern.
     *
     * @var array<string, list<ListenerDescriptor>>
     */
    private array $wildcards = [];

    /**
     * Interceptors (before phase) keyed by event class.
     *
     * @var array<string, list<ListenerDescriptor>>
     */
    private array $beforeInterceptors = [];

    /**
     * Interceptors (after phase) keyed by event class.
     *
     * @var array<string, list<ListenerDescriptor>>
     */
    private array $afterInterceptors = [];

    /** @var int Auto-incrementing listener ID. */
    private int $nextId = 0;

    /** @var int Auto-incrementing sequence for stable FIFO ordering. */
    private int $nextSequence = 0;

    /** @var array<int, array{string, int}> ID → [event, index] for removal. */
    private array $idMap = [];

    /**
     * Reverse index: event class → list of listener IDs.
     * Keeps removal O(m) where m = listeners for that event class rather than O(n) total.
     *
     * @var array<string, list<int>>
     */
    private array $eventIds = [];

    /**
     * Resolved listener cache per event class.
     * Invalidated on any mutation.
     *
     * @var array<string, list<ListenerDescriptor>>
     */
    private array $resolvedCache = [];

    /**
     * Total registered listeners via property hook.
     */
    public int $count {
        get {
            $total = 0;
            foreach ($this->listeners as $descriptors) {
                $total += count($descriptors);
            }
            return $total;
        }
    }

    // ── Register ──────────────────────────────────────────────

    /**
     * Register a listener for an event class.
     *
     * @return int Unique listener ID for removal.
     */
    public function add(
        string $eventClass,
        callable $listener,
        int $priority = 0,
        bool $once = false,
        ?string $conditionMethod = null,
    ): int {
        $id         = $this->nextId++;
        $seq        = $this->nextSequence++;
        $descriptor = new ListenerDescriptor(
            listener:        $listener,
            eventClass:      $eventClass,
            priority:        $priority,
            once:            $once,
            conditionMethod: $conditionMethod,
            id:              $id,
            sequence:        $seq,
        );

        $this->listeners[$eventClass][] = $descriptor;
        $this->idMap[$id]               = [$eventClass, count($this->listeners[$eventClass]) - 1];
        $this->eventIds[$eventClass][]  = $id;
        $this->resolvedCache            = []; // Invalidate cache

        return $id;
    }

    /**
     * Register a one-shot listener — removed after first invocation.
     */
    public function once(string $eventClass, callable $listener, int $priority = 0): int
    {
        return $this->add($eventClass, $listener, $priority, once: true);
    }

    /**
     * Register a wildcard listener matching event class patterns.
     *
     * Pattern example: 'App\\Event\\User*' matches UserCreated, UserDeleted, etc.
     */
    public function addWildcard(string $pattern, callable $listener, int $priority = 0): void
    {
        $this->wildcards[$pattern][] = new ListenerDescriptor(
            listener:   $listener,
            eventClass: $pattern,
            priority:   $priority,
        );
    }

    /**
     * Register a before-event interceptor.
     */
    public function addBefore(string $eventClass, callable $listener, int $priority = 0): void
    {
        $this->beforeInterceptors[$eventClass][] = new ListenerDescriptor(
            listener:   $listener,
            eventClass: $eventClass,
            priority:   $priority,
        );
    }

    /**
     * Register an after-event interceptor.
     */
    public function addAfter(string $eventClass, callable $listener, int $priority = 0): void
    {
        $this->afterInterceptors[$eventClass][] = new ListenerDescriptor(
            listener:   $listener,
            eventClass: $eventClass,
            priority:   $priority,
        );
    }

    /**
     * Register an event subscriber (class with multiple handler methods).
     */
    public function addSubscriber(EventSubscriberInterface $subscriber): void
    {
        foreach ($subscriber::getSubscribedEvents() as $eventClass => $params) {
            if (is_string($params)) {
                // Simple: 'methodName'
                $this->add($eventClass, [$subscriber, $params]);
            } elseif (is_array($params)) {
                if (is_string($params[0] ?? null)) {
                    // ['methodName', priority]
                    $this->add($eventClass, [$subscriber, $params[0]], (int) ($params[1] ?? 0));
                } else {
                    // Multiple: [['method1', 10], ['method2', 5]]
                    foreach ($params as $entry) {
                        $method   = $entry[0];
                        $priority = (int) ($entry[1] ?? 0);
                        $this->add($eventClass, [$subscriber, $method], $priority);
                    }
                }
            }
        }
    }

    /**
     * Register listeners from a class using #[Listener] attributes.
     */
    public function addFromAttributes(object $listenerInstance): void
    {
        $ref = new \ReflectionClass($listenerInstance);

        // Class-level #[Listener]
        foreach ($ref->getAttributes(Listener::class) as $attr) {
            $meta = $attr->newInstance();
            $conditionMethod = null;

            // Check for #[ListenWhen] on the class
            foreach ($ref->getAttributes(ListenWhen::class) as $whenAttr) {
                $conditionMethod = $whenAttr->newInstance()->method;
            }

            $this->add(
                $meta->event,
                $listenerInstance,
                $meta->priority,
                $meta->once,
                $conditionMethod,
            );
        }

        // Method-level #[Listener]
        foreach ($ref->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getAttributes(Listener::class) as $attr) {
                $meta = $attr->newInstance();
                $conditionMethod = null;

                foreach ($method->getAttributes(ListenWhen::class) as $whenAttr) {
                    $conditionMethod = $whenAttr->newInstance()->method;
                }

                $this->add(
                    $meta->event,
                    [$listenerInstance, $method->getName()],
                    $meta->priority,
                    $meta->once,
                    $conditionMethod,
                );
            }

            // #[BeforeEvent] interceptors
            foreach ($method->getAttributes(\MonkeysLegion\Events\Attribute\BeforeEvent::class) as $attr) {
                $meta = $attr->newInstance();
                $this->addBefore($meta->event, [$listenerInstance, $method->getName()], $meta->priority);
            }

            // #[AfterEvent] interceptors
            foreach ($method->getAttributes(\MonkeysLegion\Events\Attribute\AfterEvent::class) as $attr) {
                $meta = $attr->newInstance();
                $this->addAfter($meta->event, [$listenerInstance, $method->getName()], $meta->priority);
            }
        }
    }

    // ── Remove / Clear ────────────────────────────────────────

    /**
     * Remove a listener by ID.
     */
    public function remove(int $listenerId): void
    {
        if (!isset($this->idMap[$listenerId])) {
            return;
        }

        [$eventClass, $index] = $this->idMap[$listenerId];
        unset($this->idMap[$listenerId]);

        if (isset($this->listeners[$eventClass][$index])) {
            unset($this->listeners[$eventClass][$index]);
            $this->listeners[$eventClass] = array_values($this->listeners[$eventClass]);

            // Fix stale idMap indices: only iterate IDs for this event class (O(m) not O(n)).
            foreach ($this->eventIds[$eventClass] ?? [] as $id) {
                if (!isset($this->idMap[$id])) {
                    continue; // Already removed
                }
                [, $idx] = $this->idMap[$id];
                if ($idx > $index) {
                    $this->idMap[$id] = [$eventClass, $idx - 1];
                }
            }
        }

        // Purge the removed ID from the reverse index (single search, no full-array filter).
        if (isset($this->eventIds[$eventClass])) {
            $pos = array_search($listenerId, $this->eventIds[$eventClass], true);
            if ($pos !== false) {
                array_splice($this->eventIds[$eventClass], (int) $pos, 1);
            }
            if ($this->eventIds[$eventClass] === []) {
                unset($this->eventIds[$eventClass]);
            }
        }

        if (empty($this->listeners[$eventClass])) {
            unset($this->listeners[$eventClass]);
        }

        $this->resolvedCache = []; // Invalidate cache
    }

    /**
     * Remove all listeners for a specific event class.
     */
    public function removeAllForEvent(string $eventClass): void
    {
        unset($this->listeners[$eventClass]);

        // Clean idMap entries for this event using the reverse index (O(m) not O(n))
        foreach ($this->eventIds[$eventClass] ?? [] as $id) {
            unset($this->idMap[$id]);
        }

        unset($this->eventIds[$eventClass]);
    }

    /**
     * Clear all listeners, wildcards, and interceptors.
     */
    public function clear(): void
    {
        $this->listeners          = [];
        $this->wildcards          = [];
        $this->beforeInterceptors = [];
        $this->afterInterceptors  = [];
        $this->idMap              = [];
        $this->eventIds           = [];
        $this->resolvedCache      = [];
    }

    // ── PSR-14 ────────────────────────────────────────────────

    /**
     * {@inheritDoc}
     *
     * Returns listeners sorted by priority (higher first, FIFO for equal).
     * Includes parent class/interface listeners and wildcard matches.
     */
    public function getListenersForEvent(object $event): iterable
    {
        $type = $event::class;

        // Use cache if available (O(1) after first resolution)
        if (!isset($this->resolvedCache[$type])) {
            $descriptors = [];

            // Exact match + parent/interface match
            foreach ($this->listeners as $eventClass => $list) {
                if ($eventClass === $type || is_a($type, $eventClass, true)) {
                    foreach ($list as $descriptor) {
                        $descriptors[] = $descriptor;
                    }
                }
            }

            // Wildcard matches
            foreach ($this->wildcards as $pattern => $list) {
                if ($this->matchesPattern($pattern, $type)) {
                    foreach ($list as $descriptor) {
                        $descriptors[] = $descriptor;
                    }
                }
            }

            // Stable sort: priority descending, then FIFO (sequence ascending) as tie-breaker
            usort($descriptors, static fn(ListenerDescriptor $a, ListenerDescriptor $b): int =>
                ($b->priority <=> $a->priority) ?: ($a->sequence <=> $b->sequence),
            );

            $this->resolvedCache[$type] = $descriptors;
        }

        // Yield descriptors, skipping circuit-broken ones
        foreach ($this->resolvedCache[$type] as $descriptor) {
            // Circuit breaker check
            if ($descriptor->isCircuitOpen) {
                if ($descriptor->shouldAttemptReset()) {
                    // Half-open: allow one attempt
                } else {
                    continue;
                }
            }

            yield $descriptor;
        }
    }

    /**
     * Get before-event interceptors for an event class.
     *
     * @return list<ListenerDescriptor>
     */
    public function getBeforeInterceptors(object $event): array
    {
        return $this->getInterceptorsForEvent($event, $this->beforeInterceptors);
    }

    /**
     * Get after-event interceptors for an event class.
     *
     * @return list<ListenerDescriptor>
     */
    public function getAfterInterceptors(object $event): array
    {
        return $this->getInterceptorsForEvent($event, $this->afterInterceptors);
    }

    /**
     * Check if any listeners are registered for an event class.
     */
    public function hasListenersFor(string $eventClass): bool
    {
        if (isset($this->listeners[$eventClass]) && $this->listeners[$eventClass] !== []) {
            return true;
        }

        // Check parent/interface matches
        foreach ($this->listeners as $registered => $list) {
            if ($list !== [] && is_a($eventClass, $registered, true)) {
                return true;
            }
        }

        return false;
    }

    // ── Private ───────────────────────────────────────────────

    /**
     * Match an event class against a wildcard pattern.
     */
    private function matchesPattern(string $pattern, string $eventClass): bool
    {
        // Convert wildcards to regex: User* → User.*
        $regex = '/^' . str_replace(['\\*', '*'], '.*', preg_quote($pattern, '/')) . '$/';

        return (bool) preg_match($regex, $eventClass);
    }

    /**
     * Get sorted interceptors for an event from a given map.
     *
     * @param array<string, list<ListenerDescriptor>> $interceptorMap
     * @return list<ListenerDescriptor>
     */
    private function getInterceptorsForEvent(object $event, array $interceptorMap): array
    {
        $type   = $event::class;
        $result = [];

        foreach ($interceptorMap as $eventClass => $list) {
            if ($eventClass === $type || is_a($type, $eventClass, true)) {
                foreach ($list as $descriptor) {
                    $result[] = $descriptor;
                }
            }
        }

        usort($result, static fn(ListenerDescriptor $a, ListenerDescriptor $b): int =>
            $b->priority <=> $a->priority,
        );

        return $result;
    }
}