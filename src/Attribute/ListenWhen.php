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
 * Conditional listener — only invoked when a method on the listener returns true.
 *
 * NOVEL: Not available in Laravel or Symfony.
 *
 * Usage:
 *   #[Listener(event: OrderPlaced::class)]
 *   #[ListenWhen(method: 'isHighValue')]
 *   final class OnHighValueOrder {
 *       public function isHighValue(OrderPlaced $event): bool {
 *           return $event->order->total > 1000;
 *       }
 *       public function __invoke(OrderPlaced $event): void { ... }
 *   }
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final readonly class ListenWhen
{
    /**
     * @param string $method Method name on the listener class that returns bool.
     */
    public function __construct(
        public string $method,
    ) {}
}
