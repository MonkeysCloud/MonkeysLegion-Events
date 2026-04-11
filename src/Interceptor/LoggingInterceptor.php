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
use Psr\Log\LoggerInterface;

/**
 * Built-in interceptor that logs every event dispatch with PSR-3.
 */
final class LoggingInterceptor implements InterceptorInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    public function before(object $event): void
    {
        $this->logger->debug('Dispatching event: {event}', [
            'event'          => $event::class,
            'correlation_id' => method_exists($event, 'isPropagationStopped')
                ? ($event->correlationId ?? null)
                : null,
        ]);
    }

    public function after(object $event, DispatchResult $result): void
    {
        $level = $result->isClean() ? 'debug' : 'warning';

        $this->logger->log($level, 'Event dispatched: {event} ({listeners} listeners, {duration}ms)', [
            'event'     => $event::class,
            'listeners' => $result->listenersInvoked,
            'duration'  => round($result->durationMs, 3),
            'stopped'   => $result->stopped,
            'errors'    => $result->errors,
        ]);
    }
}
