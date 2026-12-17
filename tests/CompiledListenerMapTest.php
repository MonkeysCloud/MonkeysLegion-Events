<?php

declare(strict_types=1);

namespace MonkeysLegion\Events\Tests;

use MonkeysLegion\Events\Event;
use MonkeysLegion\Events\EventDispatcher;
use MonkeysLegion\Events\ListenerMapCompiler;
use MonkeysLegion\Events\ListenerProvider;
use PHPUnit\Framework\TestCase;

final class CompiledListenerMapTest extends TestCase
{
    public function testExportedMapDispatchesInPriorityAndGlobalFifoOrder(): void
    {
        $registrations = [
            ['event' => MappedEvent::class, 'service' => 'exact'],
            ['event' => '*MappedEvent', 'service' => 'wildcard', 'wildcard' => true],
            ['event' => MappedMarker::class, 'service' => 'interface'],
            ['event' => MappedBase::class, 'service' => 'parent', 'priority' => 10],
            ['event' => MappedBase::class, 'service' => 'hooks', 'phase' => 'before', 'method' => 'before'],
            ['event' => MappedEvent::class, 'service' => 'hooks', 'phase' => 'before', 'method' => 'before'],
            ['event' => MappedMarker::class, 'service' => 'hooks', 'phase' => 'after', 'method' => 'after'],
            ['event' => MappedBase::class, 'service' => 'late', 'priority' => -5],
        ];
        $compiler = new ListenerMapCompiler();
        $map = $compiler->compile([MappedEvent::class, \stdClass::class], $registrations);
        self::assertSame($map, $compiler->compile([\stdClass::class, MappedEvent::class, MappedEvent::class], $registrations));
        self::assertSame([
            'before' => [4, 5],
            'on' => [3, 0, 1, 2, 7],
            'after' => [6],
        ], $map['events'][MappedEvent::class]);

        $file = tempnam(sys_get_temp_dir(), 'ml-events-');
        self::assertNotFalse($file);
        try {
            file_put_contents($file, '<?php return ' . var_export($map, true) . ';');
            $resolved = [];
            $provider = ListenerProvider::fromCompiledMap(require $file, static function (string $id) use (&$resolved): object {
                $resolved[] = $id;
                return new MappedHandler($id);
            });
        } finally {
            unlink($file);
        }

        $dispatcher = new EventDispatcher($provider);
        $event = new MappedEvent();
        self::assertSame($event, $dispatcher->dispatch($event));
        self::assertSame(['before', 'before', 'parent', 'exact', 'wildcard', 'interface', 'late', 'after'], $event->log);
        self::assertSame(0, $dispatcher->dispatchWithResult(new \stdClass())->listenersInvoked);
        self::assertSame(['exact', 'wildcard', 'interface', 'parent', 'hooks', 'late'], $resolved);
    }

    public function testOnceConditionAndStopPropagationRemainRuntimeDecisions(): void
    {
        $map = new ListenerMapCompiler()->compile([MappedEvent::class, MappedOtherEvent::class], [
            ['event' => MappedBase::class, 'service' => 'once', 'priority' => 5, 'once' => true, 'conditionMethod' => 'allows'],
            ['event' => MappedBase::class, 'service' => 'stop', 'method' => 'stop'],
            ['event' => MappedBase::class, 'service' => 'unreachable', 'priority' => -5],
            ['event' => MappedBase::class, 'service' => 'hooks', 'phase' => 'after', 'method' => 'after'],
        ]);
        $dispatcher = new EventDispatcher(ListenerProvider::fromCompiledMap($map, MappedHandler::new(...)));

        $rejected = $dispatcher->dispatchWithResult(new MappedEvent());
        self::assertTrue($rejected->stopped);
        self::assertSame(1, $rejected->listenersInvoked);
        self::assertSame(['stop', 'after'], $rejected->event->log);

        $accepted = $dispatcher->dispatchWithResult(new MappedEvent(allow: true));
        self::assertSame(2, $accepted->listenersInvoked);
        self::assertSame(['once', 'stop', 'after'], $accepted->event->log);

        // The consumed listener must not reappear in another precompiled class or an unlisted subclass.
        foreach ([new MappedOtherEvent(allow: true), new MappedUnlistedEvent(allow: true)] as $event) {
            self::assertSame(1, $dispatcher->dispatchWithResult($event)->listenersInvoked);
            self::assertSame(['stop', 'after'], $event->log);
        }
    }

    public function testFallbackAndCompiledClassesShareCircuitBreakerState(): void
    {
        $map = new ListenerMapCompiler()->compile([MappedEvent::class], [
            ['event' => MappedBase::class, 'service' => 'fails', 'method' => 'fail'],
            ['event' => MappedBase::class, 'service' => 'ok'],
        ]);
        $dispatcher = new EventDispatcher(ListenerProvider::fromCompiledMap($map, MappedHandler::new(...)), safeMode: true);
        for ($i = 0; $i < 5; $i++) {
            $result = $dispatcher->dispatchWithResult(new MappedEvent());
            self::assertSame(['listener failed'], $result->errors);
            self::assertSame(['ok'], $result->event->log);
        }

        foreach ([new MappedUnlistedEvent(), new MappedEvent()] as $event) {
            $result = $dispatcher->dispatchWithResult($event);
            self::assertSame([], $result->errors);
            self::assertSame(['ok'], $event->log);
        }
    }

    public function testMutationsDoNotLeaveStaleMapEntries(): void
    {
        $map = new ListenerMapCompiler()->compile([MappedEvent::class], [
            ['event' => MappedBase::class, 'service' => 'parent'],
            ['event' => MappedMarker::class, 'service' => 'interface'],
            ['event' => '*MappedEvent', 'service' => 'wildcard', 'wildcard' => true],
        ]);
        $provider = ListenerProvider::fromCompiledMap($map, MappedHandler::new(...));
        $dispatcher = new EventDispatcher($provider);
        self::assertSame(['parent', 'interface', 'wildcard'], $dispatcher->dispatch(new MappedEvent())->log);
        $provider->removeAllForEvent(MappedBase::class);
        self::assertSame(['interface', 'wildcard'], $dispatcher->dispatch(new MappedEvent())->log);

        $provider->addWildcard('*Mapped*', new MappedHandler('new-wildcard'));
        $id = $provider->add(MappedEvent::class, new MappedHandler('new-exact'), priority: 5);
        $provider->addBefore(MappedEvent::class, [new MappedHandler('hooks'), 'before']);
        self::assertSame(['before', 'new-exact', 'interface', 'wildcard', 'new-wildcard'], $dispatcher->dispatch(new MappedEvent())->log);
        $provider->remove($id);
        $provider->addAfter(MappedEvent::class, [new MappedHandler('hooks'), 'after']);
        self::assertSame(['before', 'interface', 'wildcard', 'new-wildcard', 'after'], $dispatcher->dispatch(new MappedEvent())->log);
        $provider->clear();
        self::assertSame([], $dispatcher->dispatch(new MappedEvent())->log);
    }

    public function testMissingServiceMethodFailsAtBoot(): void
    {
        $map = new ListenerMapCompiler()->compile([MappedEvent::class], [
            ['event' => MappedEvent::class, 'service' => 'handler', 'method' => 'missing'],
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Listener service handler does not provide callable method missing');
        ListenerProvider::fromCompiledMap($map, MappedHandler::new(...));
    }

    public function testUnsupportedArtifactVersionFailsFast(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported compiled listener map version');
        ListenerProvider::fromCompiledMap(['version' => -1], MappedHandler::new(...));
    }
}

interface MappedMarker {}

abstract class MappedBase extends Event
{
    /** @var list<string> */
    public array $log = [];

    public function __construct(public readonly bool $allow = false)
    {
        parent::__construct();
    }
}

final class MappedEvent extends MappedBase implements MappedMarker {}
final class MappedOtherEvent extends MappedBase {}
final class MappedUnlistedEvent extends MappedBase {}

final class MappedHandler
{
    public function __construct(private readonly string $id) {}

    public static function new(string $id): self
    {
        return new self($id);
    }

    public function __invoke(MappedBase $event): void
    {
        $event->log[] = $this->id;
    }

    public function before(MappedBase $event): void
    {
        $event->log[] = 'before';
    }

    public function after(MappedBase $event): void
    {
        $event->log[] = 'after';
    }

    public function allows(MappedBase $event): bool
    {
        return $event->allow;
    }

    public function stop(MappedBase $event): void
    {
        $event->log[] = 'stop';
        $event->stopPropagation();
    }

    public function fail(MappedBase $event): never
    {
        throw new \RuntimeException('listener failed');
    }
}
