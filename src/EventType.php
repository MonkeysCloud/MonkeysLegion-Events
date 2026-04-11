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
 * Event dispatch phases for the interceptor pipeline.
 *
 * Uses PHP 8.4: backed enum with string values.
 */
enum EventType: string
{
    /** Runs before regular listeners. */
    case Before = 'before';

    /** Regular listener phase. */
    case On = 'on';

    /** Runs after all listeners complete. */
    case After = 'after';

    /**
     * Get a human-readable label.
     */
    public function label(): string
    {
        return match ($this) {
            self::Before => 'Before',
            self::On     => 'On',
            self::After  => 'After',
        };
    }
}
