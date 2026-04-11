<?php

declare(strict_types=1);

/**
 * MonkeysLegion Events v2
 *
 * @package   MonkeysLegion\Events\Attribute
 * @author    MonkeysCloud <jorge@monkeyscloud.com>
 * @license   MIT
 *
 * @requires  PHP 8.4
 */

namespace MonkeysLegion\Events\Attribute;

/**
 * Register a class or method as an event listener.
 *
 * Usage:
 *   #[Listener(event: OrderPlaced::class, priority: 10)]
 *   final class OnOrderPlaced { ... }
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final readonly class Listener
{
    /**
     * @param string $event    FQCN of the event class.
     * @param int    $priority Higher priority = runs first.
     * @param bool   $once     Remove after first invocation.
     */
    public function __construct(
        public string $event,
        public int $priority = 0,
        public bool $once = false,
    ) {}
}
