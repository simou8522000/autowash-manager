<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Hook;

use InvalidArgumentException;

/**
 * Translates SubscriberInterface declarations into WordPress hook registrations.
 *
 * This is the single point in the codebase where add_action() and add_filter()
 * are called. Everything else declares intent; this class performs it.
 *
 * WordPress makes no distinction between actions and filters at registration
 * time — add_filter() and add_action() are the same function internally — so a
 * single registration path handles both correctly.
 */
final class HookLoader
{
    private const DEFAULT_PRIORITY = 10;
    private const DEFAULT_ARG_COUNT = 1;

    /**
     * Registered hooks, retained for the diagnostics screen.
     *
     * @var list<array{hook: string, callback: string, priority: int, args: int}>
     */
    private array $registered = [];

    /**
     * Registers every hook declared by a subscriber.
     */
    public function register(SubscriberInterface $subscriber): void
    {
        foreach ($subscriber::getSubscribedEvents() as $hook => $definition) {
            foreach ($this->normalise($hook, $definition) as $handler) {
                $this->attach($subscriber, $hook, $handler);
            }
        }
    }

    /**
     * Reduces the several supported declaration shapes to one uniform form.
     *
     * @param string|array<int|string, mixed> $definition
     *
     * @return list<array{0: string, 1: int, 2: int}>
     */
    private function normalise(string $hook, string|array $definition): array
    {
        // 'init' => 'onInit'
        if (is_string($definition)) {
            return [[$definition, self::DEFAULT_PRIORITY, self::DEFAULT_ARG_COUNT]];
        }

        if ($definition === []) {
            throw new InvalidArgumentException(
                sprintf('Hook "%s" was declared with an empty handler definition.', $hook)
            );
        }

        // 'init' => [['onEarly', 1], ['onLate', 99]]
        if (is_array($definition[0] ?? null)) {
            $handlers = [];

            /** @var array<int, mixed> $entry */
            foreach ($definition as $entry) {
                if (!is_array($entry)) {
                    throw new InvalidArgumentException(
                        sprintf('Hook "%s" mixes grouped and ungrouped handler definitions.', $hook)
                    );
                }

                $handlers[] = $this->normaliseSingle($hook, $entry);
            }

            return $handlers;
        }

        // 'init' => ['onInit', 20, 2]
        return [$this->normaliseSingle($hook, $definition)];
    }

    /**
     * @param array<int|string, mixed> $entry
     *
     * @return array{0: string, 1: int, 2: int}
     */
    private function normaliseSingle(string $hook, array $entry): array
    {
        $method = $entry[0] ?? null;

        if (!is_string($method) || '' === $method) {
            throw new InvalidArgumentException(
                sprintf('Hook "%s" was declared without a valid handler method name.', $hook)
            );
        }

        $priority = isset($entry[1]) && is_numeric($entry[1])
            ? (int) $entry[1]
            : self::DEFAULT_PRIORITY;

        $argCount = isset($entry[2]) && is_numeric($entry[2])
            ? (int) $entry[2]
            : self::DEFAULT_ARG_COUNT;

        return [$method, $priority, $argCount];
    }

    /**
     * @param array{0: string, 1: int, 2: int} $handler
     */
    private function attach(SubscriberInterface $subscriber, string $hook, array $handler): void
    {
        [$method, $priority, $argCount] = $handler;

        if (!method_exists($subscriber, $method)) {
            throw new InvalidArgumentException(
                sprintf(
                    'Subscriber %s declares hook "%s" against method "%s", which does not exist.',
                    $subscriber::class,
                    $hook,
                    $method
                )
            );
        }

        // method_exists() is verified immediately above, so this array is a valid
        // callable. The annotation tells the analyser what it cannot infer from
        // a dynamic method name.
        /** @var callable(): mixed $callback */
        $callback = [$subscriber, $method];

        add_filter($hook, $callback, $priority, $argCount);

        $this->registered[] = [
            'hook'     => $hook,
            'callback' => $subscriber::class . '::' . $method,
            'priority' => $priority,
            'args'     => $argCount,
        ];
    }

    /**
     * Returns every hook this loader has registered.
     *
     * Consumed by the diagnostics screen so a support question of the form
     * "what is this plugin attaching to?" has a direct answer.
     *
     * @return list<array{hook: string, callback: string, priority: int, args: int}>
     */
    public function registeredHooks(): array
    {
        return $this->registered;
    }
}
