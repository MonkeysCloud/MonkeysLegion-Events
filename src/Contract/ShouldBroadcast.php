<?php

declare(strict_types=1);

/**
 * MonkeysLegion Events v2
 *
 * @package   MonkeysLegion\Events\Contract
 * @author    MonkeysCloud <jorge@monkeyscloud.com>
 * @license   MIT
 *
 * @requires  PHP 8.4
 */

namespace MonkeysLegion\Events\Contract;

/**
 * Marker interface for events that should be broadcast via WebSocket/SSE.
 *
 * The events package flags the intent; actual broadcast dispatch is handled
 * by the broadcasting package integration layer.
 */
interface ShouldBroadcast
{
    /**
     * The broadcast channel name(s).
     *
     * @return string|list<string>
     */
    public function broadcastOn(): string|array;
}
