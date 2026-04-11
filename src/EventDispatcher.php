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

use MonkeysLegion\Events\Interceptor\InterceptorInterface;
use MonkeysLegion\Events\Store\EventStoreInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\StoppableEventInterface;

/**
 * High-performance PSR-14 event dispatcher with interceptor pipeline,
 * metrics tracking, event store recording, and safe dispatch mode.
 *
 * Pipeline: interceptors before → regular listeners → interceptors after
 *
 * Uses PHP 8.4: match expressions, property hooks.
 */
final class EventDispatcher implements EventDispatcherInterface
{
    /** @var list<InterceptorInterface> Global interceptors. */
    private array $interceptors = [];

    /** @var int Total dispatches via property hook. */
    private int $dispatchCount = 0;

    /**
     * Total dispatches counter accessible via property hook.
     */
    public int $totalDispatches {
        get => $this->dispatchCount;
    }

    /**
     * @param ListenerProvider         $provider   The listener provider.
     * @param EventStoreInterface|null $store      Optional event store for recording.
     * @param bool                     $safeMode   Catch listener exceptions instead of throwing.
     */
    public function __construct(
        private readonly ListenerProvider $provider,
        private readonly ?EventStoreInterface $store = null,
        private readonly bool $safeMode = false,
    ) {}

    // ── Interceptor registration ──────────────────────────────

    /**
     * Add a global interceptor (runs for every dispatched event).
     */
    public function addInterceptor(InterceptorInterface $interceptor): void
    {
        $this->interceptors[] = $interceptor;
    }

    // ── Dispatch ──────────────────────────────────────────────

    /**
     * PSR-14 dispatch — returns the event after all listeners run.
     */
    public function dispatch(object $event): object
    {
        $result = $this->doDispatch($event);

        return $result->event;
    }

    /**
     * Dispatch and return the full DispatchResult with metrics.
     */
    public function dispatchWithResult(object $event): DispatchResult
    {
        return $this->doDispatch($event);
    }

    /**
     * Dispatch multiple events in sequence.
     *
     * @param list<object> $events
     * @return list<DispatchResult>
     */
    public function dispatchBatch(array $events): array
    {
        $results = [];

        foreach ($events as $event) {
            $results[] = $this->doDispatch($event);
        }

        return $results;
    }

    /**
     * Get the underlying listener provider.
     */
    public function getProvider(): ListenerProvider
    {
        return $this->provider;
    }

    // ── Private dispatch pipeline ─────────────────────────────

    private function doDispatch(object $event): DispatchResult
    {
        $this->dispatchCount++;
        $startTime = hrtime(true);
        $listenersInvoked = 0;
        $errors   = [];
        $stopped  = false;

        // Record in event store if configured
        $this->store?->record($event);

        // ── Phase 1: Global interceptors — before ────────────
        foreach ($this->interceptors as $interceptor) {
            try {
                $interceptor->before($event);
            } catch (\Throwable $e) {
                if (!$this->safeMode) {
                    throw $e;
                }
                $errors[] = 'interceptor.before: ' . $e->getMessage();
            }
        }

        // ── Phase 1b: Provider before-interceptors ───────────
        foreach ($this->provider->getBeforeInterceptors($event) as $descriptor) {
            try {
                ($descriptor->listener)($event);
            } catch (\Throwable $e) {
                if (!$this->safeMode) {
                    throw $e;
                }
                $errors[] = 'before: ' . $e->getMessage();
            }
        }

        // ── Phase 2: Regular listeners ───────────────────────
        $descriptorsToRemove = [];

        foreach ($this->provider->getListenersForEvent($event) as $descriptor) {
            // Check stoppable
            if ($event instanceof StoppableEventInterface && $event->isPropagationStopped()) {
                $stopped = true;
                break;
            }

            // Conditional listener check
            if ($descriptor->conditionMethod !== null) {
                $listener = $descriptor->listener;
                $conditionTarget = is_array($listener) ? $listener[0] : $listener;

                if (is_object($conditionTarget) && method_exists($conditionTarget, $descriptor->conditionMethod)) {
                    $shouldRun = $conditionTarget->{$descriptor->conditionMethod}($event);
                    if (!$shouldRun) {
                        continue;
                    }
                }
            }

            try {
                ($descriptor->listener)($event);
                $listenersInvoked++;
                $descriptor->recordSuccess();

                if ($descriptor->once) {
                    $descriptorsToRemove[] = $descriptor;
                }
            } catch (\Throwable $e) {
                $descriptor->recordFailure();

                if (!$this->safeMode) {
                    throw $e;
                }

                $errors[] = $e->getMessage();
            }
        }

        // Remove one-shot listeners that ran successfully
        foreach ($descriptorsToRemove as $descriptor) {
            $this->provider->remove($descriptor->id);
        }

        // ── Phase 3: Provider after-interceptors ─────────────
        $afterErrors = [];

        foreach ($this->provider->getAfterInterceptors($event) as $descriptor) {
            try {
                ($descriptor->listener)($event);
            } catch (\Throwable $e) {
                if (!$this->safeMode) {
                    throw $e;
                }
                $afterErrors[] = 'provider.after: ' . $e->getMessage();
            }
        }

        // ── Phase 4: Global interceptors — after ─────────────
        // Build a preliminary result for global interceptors that accept it
        $durationMs = (hrtime(true) - $startTime) / 1_000_000;

        $result = new DispatchResult(
            event:            $event,
            listenersInvoked: $listenersInvoked,
            durationMs:       $durationMs,
            stopped:          $stopped,
            errors:           [...$errors, ...$afterErrors],
        );

        $globalAfterErrors = [];

        foreach ($this->interceptors as $interceptor) {
            try {
                $interceptor->after($event, $result);
            } catch (\Throwable $e) {
                if (!$this->safeMode) {
                    throw $e;
                }
                $globalAfterErrors[] = 'interceptor.after: ' . $e->getMessage();
            }
        }

        // Recalculate full pipeline duration (including after-interceptors)
        $finalDurationMs = (hrtime(true) - $startTime) / 1_000_000;

        // Rebuild result with final timing and any global after errors
        if ($globalAfterErrors !== [] || $finalDurationMs !== $durationMs) {
            $result = new DispatchResult(
                event:            $result->event,
                listenersInvoked: $result->listenersInvoked,
                durationMs:       $finalDurationMs,
                stopped:          $result->stopped,
                errors:           [...$result->errors, ...$globalAfterErrors],
            );
        }

        return $result;
    }
}
