<?php

declare(strict_types=1);

/**
 * MonkeysLegion Events v2 — Test Suite
 *
 * @package   MonkeysLegion\Events\Tests
 * @author    MonkeysCloud <jorge@monkeyscloud.com>
 * @license   MIT
 *
 * @requires  PHP 8.4
 */

namespace MonkeysLegion\Events\Tests;

use MonkeysLegion\Events\Attribute\AfterEvent;
use MonkeysLegion\Events\Attribute\BeforeEvent;
use MonkeysLegion\Events\Attribute\Listener;
use MonkeysLegion\Events\Attribute\ListenWhen;
use MonkeysLegion\Events\Attribute\Subscriber;
use MonkeysLegion\Events\Contract\ShouldBroadcast;
use MonkeysLegion\Events\Contract\ShouldQueue;
use MonkeysLegion\Events\DispatchResult;
use MonkeysLegion\Events\Event;
use MonkeysLegion\Events\EventDispatcher;
use MonkeysLegion\Events\EventMetrics;
use MonkeysLegion\Events\EventSubscriberInterface;
use MonkeysLegion\Events\EventType;
use MonkeysLegion\Events\Interceptor\InterceptorInterface;
use MonkeysLegion\Events\Interceptor\TimingInterceptor;
use MonkeysLegion\Events\ListenerDescriptor;
use MonkeysLegion\Events\ListenerProvider;
use MonkeysLegion\Events\Store\EventStore;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\StoppableEventInterface;

// ── Test Event Classes ────────────────────────────────────────

class UserCreated extends Event
{
    public function __construct(
        public readonly string $email,
    ) {
        parent::__construct();
    }
}

final class OrderPlaced extends Event
{
    public function __construct(
        public readonly int $orderId,
        public readonly float $amount,
    ) {
        parent::__construct();
    }
}

final class GenericEvent extends Event {}

class ChildEvent extends UserCreated {}

// ── Test Subscriber Class ─────────────────────────────────────

final class TestSubscriber implements EventSubscriberInterface
{
    public array $handled = [];

    public static function getSubscribedEvents(): array
    {
        return [
            UserCreated::class => 'onUserCreated',
            OrderPlaced::class => ['onOrderPlaced', 10],
        ];
    }

    public function onUserCreated(UserCreated $event): void
    {
        $this->handled[] = 'user:' . $event->email;
    }

    public function onOrderPlaced(OrderPlaced $event): void
    {
        $this->handled[] = 'order:' . $event->orderId;
    }
}

// ── Test Multi-Method Subscriber ──────────────────────────────

final class MultiSubscriber implements EventSubscriberInterface
{
    public array $handled = [];

    public static function getSubscribedEvents(): array
    {
        return [
            OrderPlaced::class => [
                ['onOrderLog', 10],
                ['onOrderNotify', 5],
            ],
        ];
    }

    public function onOrderLog(OrderPlaced $event): void
    {
        $this->handled[] = 'log:' . $event->orderId;
    }

    public function onOrderNotify(OrderPlaced $event): void
    {
        $this->handled[] = 'notify:' . $event->orderId;
    }
}

// ── Test Listener with Attributes ─────────────────────────────

#[Listener(event: UserCreated::class, priority: 5)]
final class AttributeListener
{
    public array $handled = [];

    public function __invoke(UserCreated $event): void
    {
        $this->handled[] = $event->email;
    }
}

// ── Test Listener with ListenWhen ─────────────────────────────

#[Listener(event: OrderPlaced::class)]
#[ListenWhen(method: 'isHighValue')]
final class ConditionalListener
{
    public array $handled = [];

    public function isHighValue(OrderPlaced $event): bool
    {
        return $event->amount > 100.0;
    }

    public function __invoke(OrderPlaced $event): void
    {
        $this->handled[] = $event->orderId;
    }
}

// ── Test Interceptor ──────────────────────────────────────────

final class TestInterceptor implements InterceptorInterface
{
    public array $log = [];

    public function before(object $event): void
    {
        $this->log[] = 'before:' . $event::class;
    }

    public function after(object $event, DispatchResult $result): void
    {
        $this->log[] = 'after:' . $event::class . ':' . $result->listenersInvoked;
    }
}

// ── Test Listener with BeforeEvent/AfterEvent ─────────────────

final class InterceptorAttributeListener
{
    public array $log = [];

    #[BeforeEvent(event: UserCreated::class)]
    public function beforeUser(UserCreated $event): void
    {
        $this->log[] = 'before:' . $event->email;
    }

    #[AfterEvent(event: UserCreated::class)]
    public function afterUser(UserCreated $event): void
    {
        $this->log[] = 'after:' . $event->email;
    }

    #[Listener(event: UserCreated::class)]
    public function onUser(UserCreated $event): void
    {
        $this->log[] = 'on:' . $event->email;
    }
}

// ── Test ShouldQueue Listener ─────────────────────────────────

#[Listener(event: UserCreated::class)]
final class QueuedListener implements ShouldQueue
{
    public array $handled = [];

    public function __invoke(UserCreated $event): void
    {
        $this->handled[] = $event->email;
    }
}

// ── Broadcast Event ───────────────────────────────────────────

final class ChatMessage extends Event implements ShouldBroadcast
{
    public function __construct(
        public readonly string $message,
    ) {
        parent::__construct();
    }

    public function broadcastOn(): string|array
    {
        return ['chat-room', 'general'];
    }
}

// ═══════════════════════════════════════════════════════════════
// ██ TEST SUITE ████████████████████████████████████████████████
// ═══════════════════════════════════════════════════════════════

final class EventsV2Test extends TestCase
{
    // ── Event Base Class ──────────────────────────────────────

    public function test_event_creation(): void
    {
        /** @var Event $event */
        $event = new GenericEvent();

        $this->assertInstanceOf(StoppableEventInterface::class, $event);
        $this->assertFalse($event->isPropagationStopped());
        $this->assertFalse($event->isPropagationStopped);  // property hook
        $this->assertNotEmpty($event->correlationId);
        $this->assertInstanceOf(\DateTimeImmutable::class, $event->timestamp);
    }

    public function test_event_name_hook(): void
    {
        $event = new UserCreated('test@test.com');
        $this->assertSame('UserCreated', $event->name);

        $generic = new GenericEvent();
        $this->assertSame('GenericEvent', $generic->name);
    }

    public function test_event_stop_propagation(): void
    {
        $event = new GenericEvent();
        $this->assertFalse($event->isPropagationStopped);

        $event->stopPropagation();
        $this->assertTrue($event->isPropagationStopped);
        $this->assertTrue($event->isPropagationStopped());
    }

    public function test_event_correlation_id(): void
    {
        $event1 = new GenericEvent();
        $event2 = new GenericEvent();

        $this->assertNotSame($event1->correlationId, $event2->correlationId);
        $this->assertSame(32, strlen($event1->correlationId)); // 16 bytes = 32 hex chars
    }

    public function test_event_custom_fields(): void
    {
        $event = new UserCreated('jorge@monkeyscloud.com');
        $this->assertSame('jorge@monkeyscloud.com', $event->email);
    }

    // ── EventType Enum ────────────────────────────────────────

    public function test_event_type_values(): void
    {
        $this->assertSame('before', EventType::Before->value);
        $this->assertSame('on', EventType::On->value);
        $this->assertSame('after', EventType::After->value);
    }

    public function test_event_type_labels(): void
    {
        $this->assertSame('Before', EventType::Before->label());
        $this->assertSame('On', EventType::On->label());
        $this->assertSame('After', EventType::After->label());
    }

    public function test_event_type_cases(): void
    {
        $this->assertCount(3, EventType::cases());
    }

    // ── ListenerDescriptor ────────────────────────────────────

    public function test_listener_descriptor_creation(): void
    {
        $callback = fn() => null;
        $desc = new ListenerDescriptor(
            listener:   $callback,
            eventClass: UserCreated::class,
            priority:   10,
            once:       true,
        );

        $this->assertSame(UserCreated::class, $desc->eventClass);
        $this->assertSame(10, $desc->priority);
        $this->assertTrue($desc->once);
        $this->assertFalse($desc->isCircuitOpen);
        $this->assertInstanceOf(\DateTimeImmutable::class, $desc->registeredAt);
    }

    public function test_listener_descriptor_circuit_breaker(): void
    {
        $desc = new ListenerDescriptor(
            listener:         fn() => null,
            eventClass:       UserCreated::class,
            circuitThreshold: 3,
        );

        $this->assertFalse($desc->isCircuitOpen);

        $desc->recordFailure();
        $desc->recordFailure();
        $this->assertFalse($desc->isCircuitOpen);

        $desc->recordFailure(); // threshold = 3
        $this->assertTrue($desc->isCircuitOpen);
    }

    public function test_listener_descriptor_circuit_reset(): void
    {
        $desc = new ListenerDescriptor(
            listener:         fn() => null,
            eventClass:       UserCreated::class,
            circuitThreshold: 1,
        );

        $desc->recordFailure();
        $this->assertTrue($desc->isCircuitOpen);

        $desc->recordSuccess();
        $this->assertFalse($desc->isCircuitOpen);
        $this->assertSame(0, $desc->getFailureCount());
    }

    // ── DispatchResult ────────────────────────────────────────

    public function test_dispatch_result_creation(): void
    {
        $event  = new GenericEvent();
        $result = new DispatchResult(
            event:            $event,
            listenersInvoked: 3,
            durationMs:       1.234,
            stopped:          false,
            errors:           [],
        );

        $this->assertSame($event, $result->event);
        $this->assertSame(3, $result->listenersInvoked);
        $this->assertSame(1.234, $result->durationMs);
        $this->assertFalse($result->stopped);
        $this->assertTrue($result->isClean());
    }

    public function test_dispatch_result_with_errors(): void
    {
        $result = new DispatchResult(
            event:  new GenericEvent(),
            errors: ['Something failed'],
        );

        $this->assertFalse($result->isClean());
    }

    public function test_dispatch_result_to_array(): void
    {
        $result = new DispatchResult(
            event:            new GenericEvent(),
            listenersInvoked: 2,
            durationMs:       0.5,
        );

        $array = $result->toArray();
        $this->assertSame(GenericEvent::class, $array['event']);
        $this->assertSame(2, $array['listeners_invoked']);
        $this->assertSame(0.5, $array['duration_ms']);
    }

    // ── EventMetrics ──────────────────────────────────────────

    public function test_event_metrics_record(): void
    {
        $metrics = new EventMetrics();
        $metrics->record(UserCreated::class, 1.0);
        $metrics->record(UserCreated::class, 3.0);
        $metrics->record(OrderPlaced::class, 2.0);

        $this->assertSame(3, $metrics->totalCount);
        $this->assertSame(2, $metrics->countFor(UserCreated::class));
        $this->assertSame(1, $metrics->countFor(OrderPlaced::class));
    }

    public function test_event_metrics_average(): void
    {
        $metrics = new EventMetrics();
        $metrics->record(UserCreated::class, 2.0);
        $metrics->record(UserCreated::class, 4.0);

        $this->assertEqualsWithDelta(3.0, $metrics->averageFor(UserCreated::class), 0.001);
        $this->assertSame(0.0, $metrics->averageFor(OrderPlaced::class));
    }

    public function test_event_metrics_to_array(): void
    {
        $metrics = new EventMetrics();
        $metrics->record(UserCreated::class, 1.5);

        $array = $metrics->toArray();
        $this->assertArrayHasKey(UserCreated::class, $array);
        $this->assertSame(1, $array[UserCreated::class]['count']);
    }

    public function test_event_metrics_reset(): void
    {
        $metrics = new EventMetrics();
        $metrics->record(UserCreated::class, 1.0);
        $metrics->reset();

        $this->assertSame(0, $metrics->totalCount);
    }

    // ── ListenerProvider ──────────────────────────────────────

    public function test_provider_add_and_get(): void
    {
        $provider = new ListenerProvider();
        $called = false;

        $provider->add(GenericEvent::class, function () use (&$called) {
            $called = true;
        });

        $event = new GenericEvent();
        foreach ($provider->getListenersForEvent($event) as $descriptor) {
            ($descriptor->listener)($event);
        }

        $this->assertTrue($called);
    }

    public function test_provider_priority_order(): void
    {
        $provider = new ListenerProvider();
        $order = [];

        $provider->add(GenericEvent::class, function () use (&$order) {
            $order[] = 'low';
        }, priority: 0);

        $provider->add(GenericEvent::class, function () use (&$order) {
            $order[] = 'high';
        }, priority: 10);

        $event = new GenericEvent();
        foreach ($provider->getListenersForEvent($event) as $descriptor) {
            ($descriptor->listener)($event);
        }

        $this->assertSame(['high', 'low'], $order);
    }

    public function test_provider_once(): void
    {
        $provider    = new ListenerProvider();
        $dispatcher  = new EventDispatcher($provider);
        $callCount   = 0;

        $id = $provider->once(GenericEvent::class, function () use (&$callCount) {
            $callCount++;
        });

        $dispatcher->dispatch(new GenericEvent());
        $provider->remove($id); // Simulate once removal
        $dispatcher->dispatch(new GenericEvent());

        $this->assertSame(1, $callCount);
    }

    public function test_provider_remove(): void
    {
        $provider = new ListenerProvider();
        $called   = false;

        $id = $provider->add(GenericEvent::class, function () use (&$called) {
            $called = true;
        });

        $provider->remove($id);

        $event = new GenericEvent();
        foreach ($provider->getListenersForEvent($event) as $descriptor) {
            ($descriptor->listener)($event);
        }

        $this->assertFalse($called);
    }

    public function test_provider_clear(): void
    {
        $provider = new ListenerProvider();
        $provider->add(GenericEvent::class, fn() => null);
        $provider->add(UserCreated::class, fn() => null);

        $this->assertSame(2, $provider->count);

        $provider->clear();
        $this->assertSame(0, $provider->count);
    }

    public function test_provider_parent_class_match(): void
    {
        $provider = new ListenerProvider();
        $called   = false;

        $provider->add(UserCreated::class, function () use (&$called) {
            $called = true;
        });

        $event = new ChildEvent('child@test.com');
        foreach ($provider->getListenersForEvent($event) as $descriptor) {
            ($descriptor->listener)($event);
        }

        $this->assertTrue($called);
    }

    public function test_provider_wildcard(): void
    {
        $provider = new ListenerProvider();
        $matched  = [];

        $provider->addWildcard('*UserCreated', function (object $e) use (&$matched) {
            $matched[] = $e::class;
        });

        $event = new UserCreated('test@test.com');
        $descriptors = [];
        foreach ($provider->getListenersForEvent($event) as $d) {
            $descriptors[] = $d;
            ($d->listener)($event);
        }

        $this->assertCount(1, $matched);
    }

    public function test_provider_subscriber(): void
    {
        $provider   = new ListenerProvider();
        $subscriber = new TestSubscriber();

        $provider->addSubscriber($subscriber);

        $dispatcher = new EventDispatcher($provider);
        $dispatcher->dispatch(new UserCreated('test@test.com'));
        $dispatcher->dispatch(new OrderPlaced(42, 99.99));

        $this->assertSame(['user:test@test.com', 'order:42'], $subscriber->handled);
    }

    public function test_provider_multi_method_subscriber(): void
    {
        $provider   = new ListenerProvider();
        $subscriber = new MultiSubscriber();

        $provider->addSubscriber($subscriber);

        $dispatcher = new EventDispatcher($provider);
        $dispatcher->dispatch(new OrderPlaced(1, 50.0));

        $this->assertSame(['log:1', 'notify:1'], $subscriber->handled);
    }

    public function test_provider_has_listeners_for(): void
    {
        $provider = new ListenerProvider();
        $this->assertFalse($provider->hasListenersFor(UserCreated::class));

        $provider->add(UserCreated::class, fn() => null);
        $this->assertTrue($provider->hasListenersFor(UserCreated::class));
    }

    public function test_provider_remove_all_for_event(): void
    {
        $provider = new ListenerProvider();
        $provider->add(UserCreated::class, fn() => null);
        $provider->add(UserCreated::class, fn() => null);
        $provider->add(OrderPlaced::class, fn() => null);

        $provider->removeAllForEvent(UserCreated::class);

        $this->assertFalse($provider->hasListenersFor(UserCreated::class));
        $this->assertTrue($provider->hasListenersFor(OrderPlaced::class));
    }

    public function test_provider_count_hook(): void
    {
        $provider = new ListenerProvider();
        $this->assertSame(0, $provider->count);

        $provider->add(UserCreated::class, fn() => null);
        $provider->add(OrderPlaced::class, fn() => null);
        $this->assertSame(2, $provider->count);
    }

    // ── Attribute Scanning ────────────────────────────────────

    public function test_attribute_listener(): void
    {
        $provider = new ListenerProvider();
        $listener = new AttributeListener();

        $provider->addFromAttributes($listener);

        $dispatcher = new EventDispatcher($provider);
        $dispatcher->dispatch(new UserCreated('attr@test.com'));

        $this->assertSame(['attr@test.com'], $listener->handled);
    }

    public function test_attribute_conditional_listener(): void
    {
        $provider = new ListenerProvider();
        $listener = new ConditionalListener();

        $provider->addFromAttributes($listener);

        $dispatcher = new EventDispatcher($provider);

        // Low value — should NOT trigger
        $dispatcher->dispatch(new OrderPlaced(1, 50.0));
        $this->assertSame([], $listener->handled);

        // High value — should trigger
        $dispatcher->dispatch(new OrderPlaced(2, 200.0));
        $this->assertSame([2], $listener->handled);
    }

    public function test_attribute_before_after_interceptors(): void
    {
        $provider = new ListenerProvider();
        $listener = new InterceptorAttributeListener();

        $provider->addFromAttributes($listener);

        $dispatcher = new EventDispatcher($provider);
        $dispatcher->dispatch(new UserCreated('test@test.com'));

        $this->assertContains('before:test@test.com', $listener->log);
        $this->assertContains('on:test@test.com', $listener->log);
        $this->assertContains('after:test@test.com', $listener->log);

        // Verify order: before < on < after
        $beforeIdx = array_search('before:test@test.com', $listener->log);
        $onIdx     = array_search('on:test@test.com', $listener->log);
        $afterIdx  = array_search('after:test@test.com', $listener->log);

        $this->assertLessThan($onIdx, $beforeIdx);
        $this->assertLessThan($afterIdx, $onIdx);
    }

    // ── EventDispatcher ───────────────────────────────────────

    public function test_dispatcher_psr14_interface(): void
    {
        $provider   = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);

        $this->assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
    }

    public function test_dispatcher_basic_dispatch(): void
    {
        $provider = new ListenerProvider();
        $handled  = [];

        $provider->add(UserCreated::class, function (UserCreated $e) use (&$handled) {
            $handled[] = $e->email;
        });

        $dispatcher = new EventDispatcher($provider);
        $event      = new UserCreated('basic@test.com');
        $returned   = $dispatcher->dispatch($event);

        $this->assertSame($event, $returned);
        $this->assertSame(['basic@test.com'], $handled);
    }

    public function test_dispatcher_stoppable(): void
    {
        $provider = new ListenerProvider();
        $order    = [];

        $provider->add(GenericEvent::class, function (Event $e) use (&$order) {
            $order[] = 'first';
            $e->stopPropagation();
        }, priority: 10);

        $provider->add(GenericEvent::class, function () use (&$order) {
            $order[] = 'second';
        }, priority: 0);

        $dispatcher = new EventDispatcher($provider);
        $result     = $dispatcher->dispatchWithResult(new GenericEvent());

        $this->assertSame(['first'], $order);
        $this->assertTrue($result->stopped);
        $this->assertSame(1, $result->listenersInvoked);
    }

    public function test_dispatcher_with_result(): void
    {
        $provider = new ListenerProvider();
        $provider->add(GenericEvent::class, fn() => null);
        $provider->add(GenericEvent::class, fn() => null);

        $dispatcher = new EventDispatcher($provider);
        $result     = $dispatcher->dispatchWithResult(new GenericEvent());

        $this->assertSame(2, $result->listenersInvoked);
        $this->assertGreaterThan(0.0, $result->durationMs);
        $this->assertTrue($result->isClean());
    }

    public function test_dispatcher_batch(): void
    {
        $provider = new ListenerProvider();
        $count    = 0;

        $provider->add(GenericEvent::class, function () use (&$count) {
            $count++;
        });

        $dispatcher = new EventDispatcher($provider);
        $results    = $dispatcher->dispatchBatch([
            new GenericEvent(),
            new GenericEvent(),
            new GenericEvent(),
        ]);

        $this->assertCount(3, $results);
        $this->assertSame(3, $count);
    }

    public function test_dispatcher_safe_mode(): void
    {
        $provider = new ListenerProvider();
        $provider->add(GenericEvent::class, function () {
            throw new \RuntimeException('Boom!');
        });

        $dispatcher = new EventDispatcher($provider, safeMode: true);
        $result     = $dispatcher->dispatchWithResult(new GenericEvent());

        $this->assertFalse($result->isClean());
        $this->assertContains('Boom!', $result->errors);
    }

    public function test_dispatcher_unsafe_mode_throws(): void
    {
        $provider = new ListenerProvider();
        $provider->add(GenericEvent::class, function () {
            throw new \RuntimeException('Boom!');
        });

        $dispatcher = new EventDispatcher($provider, safeMode: false);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Boom!');
        $dispatcher->dispatch(new GenericEvent());
    }

    public function test_dispatcher_global_interceptor(): void
    {
        $provider    = new ListenerProvider();
        $interceptor = new TestInterceptor();

        $provider->add(GenericEvent::class, fn() => null);

        $dispatcher = new EventDispatcher($provider);
        $dispatcher->addInterceptor($interceptor);
        $dispatcher->dispatch(new GenericEvent());

        $this->assertCount(2, $interceptor->log); // before + after
        $this->assertStringStartsWith('before:', $interceptor->log[0]);
        $this->assertStringStartsWith('after:', $interceptor->log[1]);
    }

    public function test_dispatcher_timing_interceptor(): void
    {
        $provider = new ListenerProvider();
        $metrics  = new EventMetrics();
        $timing   = new TimingInterceptor($metrics);

        $provider->add(GenericEvent::class, fn() => null);

        $dispatcher = new EventDispatcher($provider);
        $dispatcher->addInterceptor($timing);
        $dispatcher->dispatch(new GenericEvent());

        $this->assertSame(1, $metrics->countFor(GenericEvent::class));
        $this->assertGreaterThan(0.0, $metrics->averageFor(GenericEvent::class));
    }

    public function test_dispatcher_total_dispatches(): void
    {
        $provider   = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);

        $this->assertSame(0, $dispatcher->totalDispatches);

        $dispatcher->dispatch(new GenericEvent());
        $dispatcher->dispatch(new GenericEvent());

        $this->assertSame(2, $dispatcher->totalDispatches);
    }

    // ── Event Store ──────────────────────────────────────────

    public function test_event_store_record(): void
    {
        $store = new EventStore();
        $store->record(new UserCreated('a@test.com'));
        $store->record(new OrderPlaced(1, 10.0));

        $this->assertSame(2, $store->count());
        $this->assertSame(2, $store->size);
    }

    public function test_event_store_of_type(): void
    {
        $store = new EventStore();
        $store->record(new UserCreated('a@test.com'));
        $store->record(new OrderPlaced(1, 10.0));
        $store->record(new UserCreated('b@test.com'));

        $users = $store->ofType(UserCreated::class);
        $this->assertCount(2, $users);
    }

    public function test_event_store_replay(): void
    {
        $store    = new EventStore();
        $provider = new ListenerProvider();
        $replayed = [];

        $provider->add(UserCreated::class, function (UserCreated $e) use (&$replayed) {
            $replayed[] = $e->email;
        });

        $store->record(new UserCreated('a@test.com'));
        $store->record(new UserCreated('b@test.com'));

        $dispatcher = new EventDispatcher($provider);
        $store->replay($dispatcher);

        $this->assertSame(['a@test.com', 'b@test.com'], $replayed);
    }

    public function test_event_store_clear(): void
    {
        $store = new EventStore();
        $store->record(new GenericEvent());
        $store->record(new GenericEvent());
        $store->clear();

        $this->assertSame(0, $store->count());
        $this->assertSame([], $store->all());
    }

    public function test_dispatcher_records_to_store(): void
    {
        $provider = new ListenerProvider();
        $store    = new EventStore();

        $dispatcher = new EventDispatcher($provider, store: $store);
        $dispatcher->dispatch(new UserCreated('stored@test.com'));

        $this->assertSame(1, $store->count());
        $this->assertInstanceOf(UserCreated::class, $store->all()[0]);
    }

    // ── Contract Markers ──────────────────────────────────────

    public function test_should_queue_marker(): void
    {
        $listener = new QueuedListener();
        $this->assertInstanceOf(ShouldQueue::class, $listener);
    }

    public function test_should_broadcast_marker(): void
    {
        $event = new ChatMessage('Hello');
        $this->assertInstanceOf(ShouldBroadcast::class, $event);
        $this->assertSame(['chat-room', 'general'], $event->broadcastOn());
    }

    // ── Attribute Classes ─────────────────────────────────────

    public function test_listener_attribute_properties(): void
    {
        $attr = new Listener(event: UserCreated::class, priority: 10, once: true);
        $this->assertSame(UserCreated::class, $attr->event);
        $this->assertSame(10, $attr->priority);
        $this->assertTrue($attr->once);
    }

    public function test_listen_when_attribute(): void
    {
        $attr = new ListenWhen(method: 'isHighValue');
        $this->assertSame('isHighValue', $attr->method);
    }

    public function test_before_event_attribute(): void
    {
        $attr = new BeforeEvent(event: OrderPlaced::class, priority: 5);
        $this->assertSame(OrderPlaced::class, $attr->event);
        $this->assertSame(5, $attr->priority);
    }

    public function test_after_event_attribute(): void
    {
        $attr = new AfterEvent(event: OrderPlaced::class);
        $this->assertSame(OrderPlaced::class, $attr->event);
        $this->assertSame(0, $attr->priority);
    }

    public function test_subscriber_attribute(): void
    {
        $attr = new Subscriber();
        $this->assertInstanceOf(Subscriber::class, $attr);
    }

    // ── Edge Cases ────────────────────────────────────────────

    public function test_dispatch_no_listeners(): void
    {
        $provider   = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);
        $result     = $dispatcher->dispatchWithResult(new GenericEvent());

        $this->assertSame(0, $result->listenersInvoked);
        $this->assertTrue($result->isClean());
    }

    public function test_provider_remove_nonexistent(): void
    {
        $provider = new ListenerProvider();
        $provider->remove(999); // Should not throw
        $this->assertSame(0, $provider->count);
    }

    public function test_circuit_breaker_skips_listener(): void
    {
        $provider = new ListenerProvider();
        $count    = 0;

        // Add a listener that always fails
        $provider->add(GenericEvent::class, function () use (&$count) {
            $count++;
            throw new \RuntimeException('fail');
        });

        $dispatcher = new EventDispatcher($provider, safeMode: true);

        // Dispatch enough times to trip the circuit (threshold=5 default)
        for ($i = 0; $i < 6; $i++) {
            $dispatcher->dispatch(new GenericEvent());
        }

        // After circuit tripped, listener should be skipped
        $result = $dispatcher->dispatchWithResult(new GenericEvent());
        // The 7th dispatch should have 0 listeners invoked (circuit open)
        $this->assertSame(0, $result->listenersInvoked);
    }

    public function test_get_provider(): void
    {
        $provider   = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);

        $this->assertSame($provider, $dispatcher->getProvider());
    }

    // ── Once auto-removal ─────────────────────────────────────

    public function test_once_listener_auto_removed_after_first_dispatch(): void
    {
        $provider   = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);
        $callCount  = 0;

        $provider->once(GenericEvent::class, function () use (&$callCount) {
            $callCount++;
        });

        $dispatcher->dispatch(new GenericEvent());
        $dispatcher->dispatch(new GenericEvent()); // Listener must already be gone

        $this->assertSame(1, $callCount);
        $this->assertSame(0, $provider->count); // Auto-removed from registry
    }

    // ── idMap integrity after multiple removals ───────────────

    public function test_remove_updates_idmap_so_later_removals_are_correct(): void
    {
        $provider = new ListenerProvider();
        $called   = [];

        $id1 = $provider->add(GenericEvent::class, function () use (&$called) { $called[] = 1; });
        $id2 = $provider->add(GenericEvent::class, function () use (&$called) { $called[] = 2; });
        $id3 = $provider->add(GenericEvent::class, function () use (&$called) { $called[] = 3; });

        // Remove the middle listener — this reindexes the array for the event class.
        // Listener 3 now sits at index 1 instead of 2; idMap must reflect that.
        $provider->remove($id2);

        // Removing listener 3 must still work with the updated index.
        $provider->remove($id3);

        $event = new GenericEvent();
        foreach ($provider->getListenersForEvent($event) as $descriptor) {
            ($descriptor->listener)($event);
        }

        $this->assertSame([1], $called); // Only listener 1 remains
        $this->assertSame(1, $provider->count);
    }

    // ── safeMode captures after-interceptor errors ────────────

    public function test_safe_mode_captures_after_interceptor_errors(): void
    {
        $provider = new ListenerProvider();

        $provider->addAfter(GenericEvent::class, function () {
            throw new \RuntimeException('after-boom');
        });

        $dispatcher = new EventDispatcher($provider, safeMode: true);
        $result     = $dispatcher->dispatchWithResult(new GenericEvent());

        $this->assertFalse($result->isClean());
        $this->assertNotEmpty(
            array_filter($result->errors, fn(string $e) => str_contains($e, 'after-boom')),
        );
    }

    // ── safeMode captures global-interceptor after errors ─────

    public function test_safe_mode_captures_global_interceptor_after_errors(): void
    {
        $provider    = new ListenerProvider();
        $interceptor = new class implements \MonkeysLegion\Events\Interceptor\InterceptorInterface {
            public function before(object $event): void {}
            public function after(object $event, \MonkeysLegion\Events\DispatchResult $result): void
            {
                throw new \RuntimeException('global-after-boom');
            }
        };

        $dispatcher = new EventDispatcher($provider, safeMode: true);
        $dispatcher->addInterceptor($interceptor);
        $result = $dispatcher->dispatchWithResult(new GenericEvent());

        $this->assertFalse($result->isClean());
        $this->assertNotEmpty(
            array_filter($result->errors, fn(string $e) => str_contains($e, 'global-after-boom')),
        );
    }
}
