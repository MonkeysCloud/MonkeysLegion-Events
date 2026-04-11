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
 * Register a class as an event subscriber with multiple handler methods.
 *
 * Usage:
 *   #[Subscriber]
 *   final class UserEventSubscriber { ... }
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Subscriber
{
    public function __construct() {}
}
