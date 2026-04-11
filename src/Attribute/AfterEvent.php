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
 * Register a method as an after-event interceptor.
 *
 * NOVEL: Runs after all regular listeners complete — useful for
 * cleanup, metrics recording, or post-processing.
 *
 * Usage:
 *   #[AfterEvent(OrderPlaced::class)]
 *   public function logOrderMetrics(OrderPlaced $event): void { ... }
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final readonly class AfterEvent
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
