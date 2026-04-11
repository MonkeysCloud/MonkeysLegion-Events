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

/**
 * Interface for event subscribers that handle multiple events.
 *
 * Subscribers return an array mapping event class names to handler methods.
 */
interface EventSubscriberInterface
{
    /**
     * Return event-to-method mappings.
     *
     * The returned array maps event class FQCNs to method name(s):
     *
     *   return [
     *       UserCreated::class => 'onUserCreated',
     *       UserDeleted::class => ['onUserDeleted', 10],  // [method, priority]
     *       OrderPlaced::class => [
     *           ['onOrderPlaced', 10],
     *           ['sendNotification', 5],
     *       ],
     *   ];
     *
     * @return array<string, string|array<int, mixed>>
     */
    public static function getSubscribedEvents(): array;
}
