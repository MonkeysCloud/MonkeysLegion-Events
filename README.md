# MonkeysLegion Events v2

[![PHP](https://img.shields.io/badge/php-%5E8.4-8892BF.svg)](https://php.net)
[![PSR-14](https://img.shields.io/badge/PSR--14-compliant-green.svg)](https://www.php-fig.org/psr/psr-14/)
[![License](https://img.shields.io/badge/license-MIT-green.svg)](LICENSE)

> High-performance PSR-14 event dispatcher with typed interceptors, attribute-based listeners, event sourcing, circuit breakers, and dispatch metrics for the MonkeysLegion framework.

## Installation

```bash
composer require monkeyscloud/monkeyslegion-events:^2.0
```

## Features

| Feature | Description |
|---|---|
| **PSR-14 Compliant** | Full `EventDispatcherInterface` + `StoppableEventInterface` |
| **5 PHP Attributes** | `#[Listener]`, `#[Subscriber]`, `#[ListenWhen]`, `#[BeforeEvent]`, `#[AfterEvent]` |
| **Priority + FIFO** | Higher priority runs first; equal priority preserves registration order |
| **One-Shot Listeners** | `once()` — auto-removed after first invocation |
| **Wildcard Listeners** | Pattern matching: `User*` catches `UserCreated`, `UserDeleted`, etc. |
| **Event Subscribers** | Multi-event handler classes (Laravel + Symfony parity) |
| **Stoppable Events** | `$event->stopPropagation()` halts the listener chain |
| **Interceptor Pipeline** | **NOVEL** — Before/After hooks (AOP-style) |
| **Conditional Listeners** | **NOVEL** — `#[ListenWhen]` with guard method |
| **Circuit Breaker** | **NOVEL** — Auto-disable failing listeners after N failures |
| **Event Store/Replay** | **NOVEL** — Record & replay events for testing/debugging |
| **Read-model projections** | Apply events synchronously to an application-owned read model without dispatching |
| **Dispatch Metrics** | **NOVEL** — Per-event timing and count tracking |
| **Correlation IDs** | **NOVEL** — Hex-based event tracing across request scope |
| **Safe Mode** | Catch listener exceptions instead of crashing |
| **Batch Dispatch** | Dispatch multiple events in sequence |
| **ShouldQueue Marker** | Flag listeners for async/queue processing |
| **ShouldBroadcast** | Flag events for WebSocket/SSE broadcasting |
| **PHP 8.4 Native** | Property hooks, backed enums, asymmetric visibility |

## Quick Start

```php
use MonkeysLegion\Events\Event;
use MonkeysLegion\Events\EventDispatcher;
use MonkeysLegion\Events\ListenerProvider;

// Define an event
final class UserCreated extends Event
{
    public function __construct(
        public readonly string $email,
    ) {
        parent::__construct();
    }
}

// Register listeners
$provider = new ListenerProvider();
$provider->add(UserCreated::class, function (UserCreated $event) {
    echo "Welcome, {$event->email}!";
});

// Dispatch
$dispatcher = new EventDispatcher($provider);
$dispatcher->dispatch(new UserCreated('jorge@monkeyscloud.com'));
```

## Build-Time Listener Map

Compile listener registrations into a PHP array at build time, then use it to construct the provider at boot. The artifact contains only data: event types, service IDs, method names, and ordered registration indexes. Listener instances are resolved at boot, once per service ID.

```php
use MonkeysLegion\Events\EventDispatcher;
use MonkeysLegion\Events\ListenerMapCompiler;
use MonkeysLegion\Events\ListenerProvider;

// Build: supply the concrete event classes and declarations in registration order.
$map = (new ListenerMapCompiler())->compile([UserCreated::class], [
    ['event' => UserCreated::class, 'service' => SendWelcomeEmail::class, 'priority' => 10],
    ['event' => '*UserCreated', 'service' => AuditLog::class, 'method' => 'record', 'wildcard' => true],
]);
file_put_contents($buildPath, '<?php return ' . var_export($map, true) . ';');

// Boot: load a trusted artifact and supply your application's service resolver.
$provider = ListenerProvider::fromCompiledMap(require $buildPath, $container->get(...));
$dispatcher = new EventDispatcher($provider);
```

`method` defaults to `__invoke`, and `phase` defaults to `on` (regular listener). Use `before` or `after` for provider interceptors. Regular non-wildcard registrations also accept `once` and `conditionMethod`. The compiler expands exact, parent, interface, and wildcard matches and orders each phase by descending priority, with registration order breaking ties. Unlisted event classes resolve lazily from the same registrations. One-shot removal, guards, stopped propagation, and circuit-breaker state still apply at runtime.

Use build-time declarations rather than adding registrations at runtime to a shared, compiled provider. The existing mutable API remains supported for compatibility and dynamic providers. Adding a registration discards the precomputed ordering and falls back to runtime resolution; removals, including successful one-shot invocations, do not require re-sorting. Rebuild the artifact when registrations or event hierarchies change. The application or CLI owns declaration discovery and atomic artifact publication; the Events package does not install an `ml optimize` hook.

## Attribute-Based Listeners

```php
use MonkeysLegion\Events\Attribute\Listener;

#[Listener(event: UserCreated::class, priority: 10)]
final class SendWelcomeEmail
{
    public function __invoke(UserCreated $event): void
    {
        // Send email to $event->email
    }
}

// Register via attribute scanning
$provider->addFromAttributes(new SendWelcomeEmail());
```

## Conditional Listeners (Novel)

```php
use MonkeysLegion\Events\Attribute\Listener;
use MonkeysLegion\Events\Attribute\ListenWhen;

#[Listener(event: OrderPlaced::class)]
#[ListenWhen(method: 'isHighValue')]
final class OnHighValueOrder
{
    public function isHighValue(OrderPlaced $event): bool
    {
        return $event->amount > 1000;
    }

    public function __invoke(OrderPlaced $event): void
    {
        // Only called when amount > 1000
    }
}
```

## Interceptor Pipeline (Novel)

AOP-style before/after hooks that wrap the regular listener chain:

```php
use MonkeysLegion\Events\Attribute\BeforeEvent;
use MonkeysLegion\Events\Attribute\AfterEvent;

final class OrderInterceptor
{
    #[BeforeEvent(event: OrderPlaced::class)]
    public function validate(OrderPlaced $event): void
    {
        // Runs BEFORE regular listeners
    }

    #[AfterEvent(event: OrderPlaced::class)]
    public function audit(OrderPlaced $event): void
    {
        // Runs AFTER all regular listeners
    }
}

$provider->addFromAttributes(new OrderInterceptor());
```

### Global Interceptors

```php
use MonkeysLegion\Events\Interceptor\TimingInterceptor;
use MonkeysLegion\Events\Interceptor\LoggingInterceptor;
use MonkeysLegion\Events\EventMetrics;

$metrics = new EventMetrics();
$dispatcher->addInterceptor(new TimingInterceptor($metrics));
$dispatcher->addInterceptor(new LoggingInterceptor($psrLogger));

$dispatcher->dispatch(new OrderPlaced(42, 99.99));

echo $metrics->countFor(OrderPlaced::class);   // 1
echo $metrics->averageFor(OrderPlaced::class);  // 0.123 ms
```

## Event Subscribers

```php
use MonkeysLegion\Events\EventSubscriberInterface;

final class UserEventSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            UserCreated::class => 'onUserCreated',
            UserDeleted::class => ['onUserDeleted', 10], // with priority
            OrderPlaced::class => [
                ['onOrderLog', 10],
                ['onOrderNotify', 5],
            ],
        ];
    }

    public function onUserCreated(UserCreated $event): void { /* ... */ }
    public function onUserDeleted(UserDeleted $event): void { /* ... */ }
    public function onOrderLog(OrderPlaced $event): void { /* ... */ }
    public function onOrderNotify(OrderPlaced $event): void { /* ... */ }
}

$provider->addSubscriber(new UserEventSubscriber());
```

## Wildcard Listeners

```php
// Matches UserCreated, UserDeleted, UserUpdated, etc.
$provider->addWildcard('*UserCreated', function (object $event) {
    // Handle any event matching the pattern
});
```

## Stoppable Events

```php
$provider->add(GenericEvent::class, function (Event $event) {
    $event->stopPropagation(); // Subsequent listeners won't run
}, priority: 10);

$provider->add(GenericEvent::class, function () {
    // This will NOT be called
}, priority: 0);
```

## Event Store & Replay (Novel)

```php
use MonkeysLegion\Events\Store\EventStore;

$store = new EventStore();
$dispatcher = new EventDispatcher($provider, store: $store);

$dispatcher->dispatch(new UserCreated('a@test.com'));
$dispatcher->dispatch(new OrderPlaced(1, 50.0));

// Query recorded events
$users = $store->ofType(UserCreated::class); // [UserCreated]
echo $store->size; // 2

// Replay all events through another dispatcher
$store->replay($anotherDispatcher);
```

## Read-model projections

Use a `Projector` per read model. Register one callable per concrete event class using its declared `::class` name. The callable receives the original event object and updates the read model; its return value is ignored. Plain PHP objects work just like subclasses of `Event`.

```php
use MonkeysLegion\Events\Projection\Projector;
use MonkeysLegion\Events\Store\EventStore;

final readonly class StockReceived
{
    public function __construct(public string $sku, public int $quantity) {}
}

final readonly class StockShipped
{
    public function __construct(public string $sku, public int $quantity) {}
}

$stockBySku = [];
$inventory = new Projector([
    StockReceived::class => static function (StockReceived $event) use (&$stockBySku): void {
        $stockBySku[$event->sku] = ($stockBySku[$event->sku] ?? 0) + $event->quantity;
    },
    StockShipped::class => static function (StockShipped $event) use (&$stockBySku): void {
        $stockBySku[$event->sku] = ($stockBySku[$event->sku] ?? 0) - $event->quantity;
    },
]);

// Live update: explicitly apply an event at the application's chosen transaction boundary.
$inventory->apply(new StockReceived('ABC', 10));

// Rebuild: start with an empty target and apply the full history in source order.
$history = new EventStore(); // In-memory example history, not a durable log.
$history->record(new StockReceived('ABC', 10));
$history->record(new StockShipped('ABC', 3));
$stockBySku = [];
$inventory->applyAll($history->all()); // ['ABC' => 7] in $stockBySku
```

`apply()` ignores unmapped events; it does not match parents, interfaces, or wildcards. `applyAll()` accepts arrays or generators, processes values in iteration order, and neither sorts nor deduplicates. Both methods call handlers directly: they do not dispatch events, check stopped propagation, or consult listener guards. Keep projection handlers limited to read-model writes so that rebuilds don't repeat unrelated side effects.

**Transactions and checkpoints are application responsibilities.** A handler or source failure propagates immediately; completed writes are not rolled back by the helper. For a durable consumer, read from an ordered source with stable positions. Call `apply()` for each event (or `applyAll()` for a batch), and advance the durable checkpoint only on success, including for intentionally skipped events. When possible, commit the read-model writes and checkpoint in the same transaction; if they cannot be committed atomically, commit the writes first and make updates idempotent or deduplicate using a stable source event ID so retries are safe. The package's in-memory `EventStore` is useful for tests and demos, not a durable log; its array keys and event correlation IDs are not durable checkpoints. The helper does not manage storage, transactions, checkpoints, retries, or read-model resets.

## Dispatch Result & Metrics

```php
$result = $dispatcher->dispatchWithResult(new UserCreated('test@test.com'));

echo $result->listenersInvoked; // 3
echo $result->durationMs;       // 0.456
echo $result->stopped;           // false
echo $result->isClean();         // true (no errors)

// Batch dispatch
$results = $dispatcher->dispatchBatch([
    new UserCreated('a@test.com'),
    new OrderPlaced(1, 50.0),
]);
```

## Circuit Breaker (Novel)

Listeners that fail repeatedly are auto-disabled:

```php
$descriptor = new ListenerDescriptor(
    listener:         fn() => throw new \RuntimeException('fail'),
    eventClass:       OrderPlaced::class,
    circuitThreshold: 3,    // Trip after 3 failures
    circuitResetTime: 60,   // Try again after 60 seconds
);
```

## Safe Mode

```php
// Catch listener exceptions instead of crashing
$dispatcher = new EventDispatcher($provider, safeMode: true);

$result = $dispatcher->dispatchWithResult(new OrderPlaced(1, 50.0));
// Errors captured in $result->errors instead of throwing
```

## Async/Queue Markers

```php
use MonkeysLegion\Events\Contract\ShouldQueue;

#[Listener(event: OrderPlaced::class)]
final class ProcessPayment implements ShouldQueue
{
    public function __invoke(OrderPlaced $event): void
    {
        // Will be dispatched to queue by integration layer
    }
}
```

## Correlation Tracking

```php
$event = new UserCreated('test@test.com');
echo $event->correlationId;  // "a1b2c3d4..." (auto-generated 32-char hex correlation ID)
echo $event->name;            // "UserCreated" (auto-derived)
echo $event->timestamp;       // DateTimeImmutable
```

## PHP 8.4 Features Used

| Feature | Where |
|---|---|
| **Property Hooks** | `Event::$isPropagationStopped`, `Event::$name`, `EventMetrics`, `ListenerProvider::$count`, `EventStore::$size`, `EventDispatcher::$totalDispatches` |
| **Asymmetric Visibility** | `Event::$timestamp`, `Event::$correlationId`, `ListenerDescriptor` |
| **Backed Enum** | `EventType` (Before/On/After) |
| **`readonly` classes** | `DispatchResult`, all Attributes |
| **`match` expressions** | `EventType::label()` |
| **`new` in initializers** | `Event::$timestamp`, `ListenerDescriptor::$registeredAt` |
| **PHP 8 Attributes** | 5 attributes across `Attribute/` namespace |

## Changelog

### 2.0.0 — Complete Rebuild

**BREAKING CHANGE**: Full API redesign from v1.

- **Architecture**: Replaced minimal PSR-14 shim with full interceptor-pipeline dispatcher
- **5 Attributes**: `#[Listener]`, `#[Subscriber]`, `#[ListenWhen]`, `#[BeforeEvent]`, `#[AfterEvent]`
- **Contracts**: `ShouldQueue`, `ShouldBroadcast`, `EventSubscriberInterface`
- **Interceptors**: `InterceptorInterface`, `LoggingInterceptor`, `TimingInterceptor`
- **Event Store**: In-memory record & replay for testing/debugging/event sourcing
- **Novel Features**: Conditional listeners, circuit breaker, wildcard matching, correlation tracking, dispatch metrics, batch dispatch, safe mode
- **PHP 8.4**: Property hooks, backed enums, asymmetric visibility, `new` in initializers
- **Tests**: 59 tests, 119 assertions

## Requirements

- PHP 8.4+
- `psr/event-dispatcher` ^1.0

### Optional

- `psr/log` ^3.0 — For `LoggingInterceptor`

## License

MIT