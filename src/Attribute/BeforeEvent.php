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
 * Register a method as a before-event interceptor.
 *
 * NOVEL: Runs before regular listeners — useful for validation,
 * logging, or pre-processing. Inspired by AOP advice patterns.
 *
 * Usage:
 *   #[BeforeEvent(OrderPlaced::class)]
 *   public function validateOrder(OrderPlaced $event): void { ... }
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final readonly class BeforeEvent
{
    /**
     * @param string $event    FQCN of the event class.
     * @param int    $priority Higher priority = runs first.
     */
    public function __construct(
        public string $event,
        public int $priority = 0,
    ) {}
}
