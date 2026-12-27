<?php

declare(strict_types=1);

namespace MonkeysLegion\Events\Tests;

use MonkeysLegion\Events\Event;
use MonkeysLegion\Events\EventDispatcher;
use MonkeysLegion\Events\ListenerProvider;
use MonkeysLegion\Events\Projection\Projector;
use MonkeysLegion\Events\Store\EventStore;
use PHPUnit\Framework\TestCase;

final class ProjectorTest extends TestCase
{
    public function testAppliesOnlyExactlyMappedEvents(): void
    {
        $readModel = new ProjectionTotals();
        $projector = new Projector([ProjectionIncrement::class => [$readModel, 'increment']]);

        $projector->apply(new \stdClass());
        $projector->apply(new ProjectionSpecialIncrement(100));
        self::assertSame(0, $readModel->total);

        $projector->apply(new ProjectionIncrement(3));
        self::assertSame(3, $readModel->total);
    }

    public function testAppliesAnIterableInOrderWithoutDeduplicatingOrUsingKeys(): void
    {
        $applied = [];
        $projector = new Projector([
            ProjectionIncrement::class => static function (ProjectionIncrement $event) use (&$applied): void {
                $applied[] = $event->amount;
            },
        ]);
        $events = static function (): iterable {
            $first = new ProjectionIncrement(2);
            yield 12 => $first;
            yield 3 => new ProjectionIncrement(1);
            yield 12 => $first;
        };

        $projector->applyAll($events());
        $projector->applyAll([]);
        self::assertSame([2, 1, 2], $applied);
    }

    public function testFailurePropagatesWithoutReadingAheadOrRollingBackEarlierWrites(): void
    {
        $readModel = new ProjectionTotals();
        $failure = new \RuntimeException('read model write failed');
        $projector = new Projector([
            ProjectionIncrement::class => [$readModel, 'increment'],
            ProjectionSpecialIncrement::class => static fn() => throw $failure,
        ]);
        $events = static function (): iterable {
            yield new ProjectionIncrement(2);
            yield new ProjectionSpecialIncrement(3);
            self::fail('The source advanced past the failed event');
        };

        try {
            $projector->applyAll($events());
            self::fail('The handler failure did not propagate');
        } catch (\RuntimeException $caught) {
            self::assertSame($failure, $caught);
            self::assertSame(2, $readModel->total);
        }
    }

    public function testRebuildFromStoreDoesNotRedispatchOrRespectStoppedPropagation(): void
    {
        $notifications = 0;
        $provider = new ListenerProvider();
        $provider->add(
            ProjectionStoppedEvent::class,
            static function (ProjectionStoppedEvent $event) use (&$notifications): void {
                ++$notifications;
                $event->stopPropagation();
            },
        );
        $store = new EventStore();
        $dispatcher = new EventDispatcher($provider, store: $store);
        $event = new ProjectionStoppedEvent();
        $dispatcher->dispatch($event);
        self::assertTrue($event->isPropagationStopped());

        $projected = [];
        $projector = new Projector([
            ProjectionStoppedEvent::class => static function (ProjectionStoppedEvent $event) use (&$projected): void {
                $projected[] = $event;
            },
        ]);
        $projector->applyAll($store->all());

        self::assertSame([$event], $projected);
        self::assertSame(1, $notifications);
        self::assertSame([$event], $store->all());
    }
}

final class ProjectionTotals
{
    public int $total = 0;

    public function increment(ProjectionIncrement $event): void
    {
        $this->total += $event->amount;
    }
}

readonly class ProjectionIncrement
{
    public function __construct(public int $amount)
    {
    }
}

final readonly class ProjectionSpecialIncrement extends ProjectionIncrement
{
}

final class ProjectionStoppedEvent extends Event
{
}
