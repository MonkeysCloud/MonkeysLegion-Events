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
     * Lazily resolved phases, from compiled indexes when available.
     *
     * @var array<string, array<string, list<ListenerDescriptor>>>
     */
    private array $resolvedCache = [];

    /** @var array<string, array{before: list<int>, on: list<int>, after: list<int>}> */
    private array $compiled = [];

    /** @var array<int, ListenerDescriptor> Active compiled descriptors keyed by registration sequence. */
    private array $compiledDescriptors = [];

    /**
     * Bind a trusted artifact from ListenerMapCompiler to runtime service instances.
     * The resolver is called once per distinct service ID when the provider is built.
     *
     * @param array $map Artifact returned by ListenerMapCompiler::compile().
     * @param callable(string): object $resolveService
     */
    public static function fromCompiledMap(array $map, callable $resolveService): self
    {
        if (($map['version'] ?? null) !== ListenerMapCompiler::VERSION) {
            throw new \InvalidArgumentException('Unsupported compiled listener map version. Rebuild the map.');
        }

        $provider = new self();
        $services = [];
        foreach ($map['registrations'] as $registration) {
            $service = $registration['service'];
            $instance = $services[$service] ??= $resolveService($service);
            $method = $registration['method'];
            $listener = [$instance, $method];
            if (!is_object($instance) || !is_callable($listener)) {
                throw new \InvalidArgumentException("Listener service {$service} does not provide callable method {$method}.");
            }

            $event = $registration['event'];
            $priority = $registration['priority'];
            $descriptor = match ($registration['phase']) {
                'before' => $provider->registerUnmanaged($provider->beforeInterceptors, $event, $listener, $priority),
                'after' => $provider->registerUnmanaged($provider->afterInterceptors, $event, $listener, $priority),
                'on' => $registration['wildcard']
                    ? $provider->registerUnmanaged($provider->wildcards, $event, $listener, $priority)
                    : $provider->registerListener($event, $listener, $priority, $registration['once'], $registration['conditionMethod']),
            };
            $provider->compiledDescriptors[$descriptor->sequence] = $descriptor;
        }
        $provider->compiled = $map['events'];

        return $provider;
    }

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
     * For shared compiled providers, prefer build-time declarations: adding a
     * listener at runtime discards the precomputed map.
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
        $this->invalidateRegistrationMap();

        return $this->registerListener($eventClass, $listener, $priority, $once, $conditionMethod)->id;
    }

    private function registerListener(
        string $eventClass,
        callable $listener,
        int $priority,
        bool $once,
        ?string $conditionMethod,
    ): ListenerDescriptor {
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

        return $descriptor;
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
        $this->invalidateRegistrationMap();
        $this->registerUnmanaged($this->wildcards, $pattern, $listener, $priority);
    }

    /**
     * Register a before-event interceptor.
     */
    public function addBefore(string $eventClass, callable $listener, int $priority = 0): void
    {
        $this->invalidateRegistrationMap();
        $this->registerUnmanaged($this->beforeInterceptors, $eventClass, $listener, $priority);
    }

    /**
     * Register an after-event interceptor.
     */
    public function addAfter(string $eventClass, callable $listener, int $priority = 0): void
    {
        $this->invalidateRegistrationMap();
        $this->registerUnmanaged($this->afterInterceptors, $eventClass, $listener, $priority);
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
            unset($this->compiledDescriptors[$this->listeners[$eventClass][$index]->sequence]);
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
        foreach ($this->listeners[$eventClass] ?? [] as $descriptor) {
            unset($this->compiledDescriptors[$descriptor->sequence]);
        }
        unset($this->listeners[$eventClass]);

        // Clean idMap entries for this event using the reverse index (O(m) not O(n))
        foreach ($this->eventIds[$eventClass] ?? [] as $id) {
            unset($this->idMap[$id]);
        }

        unset($this->eventIds[$eventClass]);
        $this->resolvedCache = [];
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
        $this->invalidateRegistrationMap();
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
        foreach ($this->resolvePhase($event::class, EventType::On) as $descriptor) {
            if ($descriptor->isCircuitOpen && !$descriptor->shouldAttemptReset()) {
                continue;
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
        return $this->resolvePhase($event::class, EventType::Before);
    }

    /**
     * Get after-event interceptors for an event class.
     *
     * @return list<ListenerDescriptor>
     */
    public function getAfterInterceptors(object $event): array
    {
        return $this->resolvePhase($event::class, EventType::After);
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

    /** @param array<string, list<ListenerDescriptor>> $target */
    private function registerUnmanaged(array &$target, string $eventClass, callable $listener, int $priority): ListenerDescriptor
    {
        $descriptor = new ListenerDescriptor(
            listener:   $listener,
            eventClass: $eventClass,
            priority:   $priority,
            sequence:   $this->nextSequence++,
        );
        $target[$eventClass][] = $descriptor;

        return $descriptor;
    }

    private function invalidateRegistrationMap(): void
    {
        $this->compiled = [];
        $this->compiledDescriptors = [];
        $this->resolvedCache = [];
    }

    /** @return list<ListenerDescriptor> */
    private function resolvePhase(string $type, EventType $phase): array
    {
        $key = $phase->value;
        if (isset($this->resolvedCache[$type][$key])) {
            return $this->resolvedCache[$type][$key];
        }
        if (isset($this->compiled[$type][$key])) {
            $result = [];
            foreach ($this->compiled[$type][$key] as $sequence) {
                // A one-shot or explicitly removed listener is no longer in the active map.
                if (isset($this->compiledDescriptors[$sequence])) {
                    $result[] = $this->compiledDescriptors[$sequence];
                }
            }

            return $this->resolvedCache[$type][$key] = $result;
        }

        $registrations = match ($phase) {
            EventType::Before => $this->beforeInterceptors,
            EventType::On => $this->listeners,
            EventType::After => $this->afterInterceptors,
        };
        $result = [];
        foreach ($registrations as $eventClass => $list) {
            if (ListenerMapCompiler::matches($type, $eventClass, false)) {
                array_push($result, ...$list);
            }
        }
        if ($phase === EventType::On) {
            foreach ($this->wildcards as $pattern => $list) {
                if (ListenerMapCompiler::matches($type, $pattern, true)) {
                    array_push($result, ...$list);
                }
            }
        }
        usort($result, static fn(ListenerDescriptor $a, ListenerDescriptor $b): int =>
            ($b->priority <=> $a->priority) ?: ($a->sequence <=> $b->sequence),
        );

        return $this->resolvedCache[$type][$key] = $result;
    }
}