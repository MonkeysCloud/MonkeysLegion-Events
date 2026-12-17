<?php

declare(strict_types=1);

namespace MonkeysLegion\Events;

/** Produces a data-only listener map for known event classes at build time. */
final class ListenerMapCompiler
{
    public const VERSION = 1;

    /**
     * Supply registrations in registration order. Service IDs are opaque to the compiler.
     * The resulting map can be exported to PHP with var_export().
     *
     * @param iterable<class-string> $eventClasses Known event classes, not listener targets.
     * @param list<array{event: string, service: string, method?: string, phase?: 'before'|'on'|'after',
     *     priority?: int, wildcard?: bool, once?: bool, conditionMethod?: ?string}> $registrations
     * @return array{
     *     version: int,
     *     registrations: list<array{event: string, service: string, method: string, phase: 'before'|'on'|'after',
     *         priority: int, wildcard: bool, once: bool, conditionMethod: ?string}>,
     *     events: array<class-string, array{before: list<int>, on: list<int>, after: list<int>}>
     * }
     */
    public function compile(iterable $eventClasses, array $registrations): array
    {
        $definitions = [];
        foreach ($registrations as $registration) {
            $event = $registration['event'];
            $service = $registration['service'];
            $method = $registration['method'] ?? '__invoke';
            $phase = $registration['phase'] ?? EventType::On->value;
            $wildcard = $registration['wildcard'] ?? false;
            $once = $registration['once'] ?? false;
            $condition = $registration['conditionMethod'] ?? null;

            if ($event === '' || $service === '' || $method === '' || $condition === '' || EventType::tryFrom($phase) === null) {
                throw new \InvalidArgumentException('Invalid listener registration.');
            }
            if (($wildcard && ($once || $condition !== null))
                || ($phase !== EventType::On->value && ($wildcard || $once || $condition !== null))) {
                throw new \InvalidArgumentException('Wildcard listeners cannot have guards or be one-shot; interceptors must use an event type and neither option.');
            }

            $definitions[] = [
                'event' => $event,
                'service' => $service,
                'method' => $method,
                'phase' => $phase,
                'priority' => $registration['priority'] ?? 0,
                'wildcard' => $wildcard,
                'once' => $once,
                'conditionMethod' => $condition,
            ];
        }

        $orderedIds = array_keys($definitions);
        usort($orderedIds, static fn(int $a, int $b): int =>
            ($definitions[$b]['priority'] <=> $definitions[$a]['priority']) ?: ($a <=> $b),
        );

        $events = [];
        foreach ($eventClasses as $class) {
            if (!class_exists($class)) {
                throw new \InvalidArgumentException("Cannot compile listener map for unknown event class {$class}.");
            }
            $type = new \ReflectionClass($class)->getName();
            if (isset($events[$type])) {
                continue;
            }

            $phases = ['before' => [], 'on' => [], 'after' => []];
            foreach ($orderedIds as $id) {
                $definition = $definitions[$id];
                if (self::matches($type, $definition['event'], $definition['wildcard'])) {
                    $phases[$definition['phase']][] = $id;
                }
            }
            $events[$type] = $phases;
        }
        ksort($events, SORT_STRING);

        return ['version' => self::VERSION, 'registrations' => $definitions, 'events' => $events];
    }

    /** @internal Shared by build-time compilation and runtime fallback. */
    public static function matches(string $eventClass, string $target, bool $wildcard): bool
    {
        if (!$wildcard) {
            return $target === $eventClass || is_a($eventClass, $target, true);
        }

        $regex = '/^' . str_replace('\\*', '.*', preg_quote($target, '/')) . '$/';

        return (bool) preg_match($regex, $eventClass);
    }
}
