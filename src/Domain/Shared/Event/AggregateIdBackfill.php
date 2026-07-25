<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Shared\Event;

use ReflectionClass;
use ReflectionNamedType;

/**
 * Replaces the placeholder identifier in a recorded event once the aggregate has
 * been given a real one.
 *
 * THE INVARIANT. An aggregate records events before it is persisted, so an event
 * describing a not-yet-saved aggregate has no id to carry. Every aggregate here
 * writes zero in that slot. Zero is safe to use as the placeholder precisely
 * because AbstractId refuses it: no real identifier in this domain can ever be
 * zero, so a zero in a recorded event means "not assigned yet" and can mean
 * nothing else.
 *
 * The invariant this enforces is therefore: once assignId() has run, no buffered
 * event may still carry that placeholder.
 *
 * WHY THIS IS NOT PER-EVENT CODE. Each aggregate used to rewrite exactly one
 * event class — its `...Created` — by hand, naming the type and rebuilding it
 * literally. That worked for the case anyone thought about and silently failed
 * for every other: an aggregate mutated before its first save emitted `Updated`,
 * `Deactivated` or a transition event carrying a zero, and nothing corrected it.
 * The rule was written for a known case rather than for the invariant, which is
 * why it held in one place and leaked in twenty-five.
 *
 * HOW AN EVENT'S OWN ID IS IDENTIFIED. By position and by value, both of which
 * must hold:
 *
 *   1. It is the FIRST constructor parameter. Every domain event in this project
 *      declares its own aggregate's id first and its references afterwards —
 *      uniformly, across all thirty-five of them.
 *   2. It currently holds the placeholder. A reference to another aggregate
 *      (branchId, customerId, vehicleId) is a persisted id and cannot be zero,
 *      so no reference can ever match.
 *
 * Requiring both is what makes this safe rather than clever. Position alone
 * would rewrite a legitimate value; value alone could in principle match a
 * future field that is not an identifier. Together they identify exactly the
 * slot that was left blank.
 *
 * WHAT IT REFUSES TO TOUCH. An event whose first parameter is not a plain int,
 * or is not a promoted property, or does not hold the placeholder, is returned
 * unchanged. An event that genuinely has no aggregate id is therefore left
 * alone rather than reshaped, and stays visible as what it is.
 *
 * The event is rebuilt rather than mutated: events are readonly by design, which
 * is the property that stops a listener altering what a later listener sees.
 * Rebuilding is also exactly what the hand-written rewrites did, so the
 * observable behaviour of a backfilled `...Created` event is unchanged.
 */
final class AggregateIdBackfill
{
    /**
     * The value an aggregate writes for its own id before it has one.
     */
    public const PLACEHOLDER = 0;

    /**
     * Returns the event with its placeholder id replaced, or the same event when
     * it carries no placeholder.
     *
     * The id is always a real one: callers pass AbstractId::toInt(), and
     * AbstractId refuses anything below 1.
     */
    public static function apply(EventInterface $event, int $aggregateId): EventInterface
    {
        $reflection  = new ReflectionClass($event);
        $constructor = $reflection->getConstructor();

        if (null === $constructor) {
            return $event;
        }

        $parameters = $constructor->getParameters();

        if ($parameters === []) {
            return $event;
        }

        $first = $parameters[0];
        $type  = $first->getType();

        if (!$type instanceof ReflectionNamedType || 'int' !== $type->getName() || $type->allowsNull()) {
            return $event;
        }

        $arguments = [];

        foreach ($parameters as $parameter) {
            // A constructor argument that is not also a promoted property cannot
            // be read back, so the event cannot be faithfully rebuilt. Leaving it
            // untouched is the honest outcome.
            if (!$reflection->hasProperty($parameter->getName())) {
                return $event;
            }

            $arguments[] = $reflection->getProperty($parameter->getName())->getValue($event);
        }

        if (self::PLACEHOLDER !== $arguments[0]) {
            return $event;
        }

        $arguments[0] = $aggregateId;

        $rebuilt = $reflection->newInstanceArgs($arguments);

        return $rebuilt instanceof EventInterface ? $rebuilt : $event;
    }
}
