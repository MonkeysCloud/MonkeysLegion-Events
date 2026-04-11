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
 * Marker interface for listeners that should be queued for async processing.
 *
 * The events package flags the intent; actual queue dispatch is handled
 * by the queue package integration layer.
 */
interface ShouldQueue
{
}
