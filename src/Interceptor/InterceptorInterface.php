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

/**
 * Typed interceptor contract for before/after event hooks.
 *
 * NOVEL: Inspired by Java Spring AOP advice and C# middleware patterns.
 * Not available in Laravel or Symfony event systems.
 */
interface InterceptorInterface
{
    /**
     * Called before regular listeners are invoked.
     *
     * @param object $event The event about to be dispatched.
     */
    public function before(object $event): void;

    /**
     * Called after all regular listeners have been invoked.
     *
     * @param object         $event  The dispatched event.
     * @param DispatchResult $result The dispatch result with metrics.
     */
    public function after(object $event, DispatchResult $result): void;
}
