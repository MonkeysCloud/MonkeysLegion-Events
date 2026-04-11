<?php

declare(strict_types=1);

/**
 * MonkeysLegion Events v2
 *
 * @package   MonkeysLegion\Events\Interceptor
 * @author    MonkeysCloud <jorge@monkeyscloud.com>
 * @license   MIT
 *
 * @requires  PHP 8.4
 */

namespace MonkeysLegion\Events\Interceptor;

use MonkeysLegion\Events\DispatchResult;
use MonkeysLegion\Events\EventMetrics;

/**
 * Built-in interceptor that records dispatch duration into EventMetrics.
 */
final class TimingInterceptor implements InterceptorInterface
{
    public function __construct(
        private readonly EventMetrics $metrics,
    ) {}

    public function before(object $event): void
    {
        // Timing starts in the dispatcher; this interceptor only records after.
    }

    public function after(object $event, DispatchResult $result): void
    {
        $this->metrics->record($event::class, $result->durationMs);
    }

    /**
     * Get the metrics instance for inspection.
     */
    public function getMetrics(): EventMetrics
    {
        return $this->metrics;
    }
}
