<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Hook;

/**
 * Contract for a class that responds to WordPress hooks.
 *
 * Calling add_action() or add_filter() inside a constructor is prohibited
 * project-wide (ADR-006). Three concrete problems motivate the rule:
 *
 *   1. Discoverability — "what runs on init?" becomes unanswerable in a mature
 *      plugin without reading every file. With subscribers, one grep over
 *      getSubscribedEvents yields the complete hook surface.
 *   2. Testability — a constructor with a side effect cannot be instantiated in
 *      a test without WordPress loaded. Subscribers are inert data until the
 *      HookLoader registers them.
 *   3. Ordering — priorities become declarative and visible rather than
 *      scattered across constructors.
 *
 * Supported map formats:
 *
 *   // Single handler, default priority 10, 1 argument
 *   'init' => 'onInit'
 *
 *   // Handler with explicit priority
 *   'init' => ['onInit', 20]
 *
 *   // Handler with explicit priority and argument count
 *   'save_post' => ['onSavePost', 10, 3]
 *
 *   // Several handlers on one hook
 *   'init' => [
 *       ['onInitEarly', 1],
 *       ['onInitLate', 99],
 *   ]
 *
 * @see \AutoWash\Manager\Core\Hook\HookLoader
 */
interface SubscriberInterface
{
    /**
     * Maps WordPress hook names to handler methods on this class.
     *
     * Static so that the hook surface can be inspected without constructing the
     * subscriber — which is what makes the map analysable by tooling.
     *
     * @return array<string, string|array<int|string, mixed>>
     */
    public static function getSubscribedEvents(): array;
}
