<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Config;

/**
 * Typed access to plugin settings.
 *
 * All settings live under a single `autowash_settings` option rather than one option
 * per setting. WordPress autoloads options on every request, so fifty separate
 * autoloaded options means fifty rows fetched on every page view of the site,
 * including pages that have nothing to do with this plugin. One option is one
 * row.
 *
 * Reads are memoised for the request. Writes go through set(), which keeps the
 * memo and the database in step.
 *
 * The typed getters exist because option values survive round-trips through
 * serialisation, manual database edits and import/export tools, any of which can
 * turn an integer into a numeric string. Callers should not each re-derive that
 * defensive handling.
 */
final class Config
{
    public const OPTION_KEY = 'autowash_settings';

    /**
     * @var array<string, mixed>|null
     */
    private ?array $cache = null;

    /**
     * Defaults applied when a key has never been set.
     *
     * @var array<string, mixed>
     */
    private const DEFAULTS = [
        'log_level'                => 'warning',
        'log_retention_days'       => 30,
        'delete_data_on_uninstall' => false,
        'default_branch_id'        => 0,
        'currency'                 => 'USD',
    ];

    /**
     * Reads a setting, falling back to the declared default.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $settings = $this->load();

        if (array_key_exists($key, $settings)) {
            return $settings[$key];
        }

        if (array_key_exists($key, self::DEFAULTS)) {
            return self::DEFAULTS[$key];
        }

        return $default;
    }

    public function getString(string $key, string $default = ''): string
    {
        $value = $this->get($key, $default);

        return is_scalar($value) ? (string) $value : $default;
    }

    public function getInt(string $key, int $default = 0): int
    {
        $value = $this->get($key, $default);

        return is_numeric($value) ? (int) $value : $default;
    }

    public function getBool(string $key, bool $default = false): bool
    {
        $value = $this->get($key, $default);

        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value === 1;
        }

        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
        }

        return $default;
    }

    /**
     * @param array<array-key, mixed> $default
     *
     * @return array<array-key, mixed>
     */
    public function getArray(string $key, array $default = []): array
    {
        $value = $this->get($key, $default);

        return is_array($value) ? $value : $default;
    }

    public function set(string $key, mixed $value): void
    {
        $settings       = $this->load();
        $settings[$key] = $value;

        $this->persist($settings);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function setMany(array $values): void
    {
        $this->persist(array_merge($this->load(), $values));
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->load());
    }

    public function forget(string $key): void
    {
        $settings = $this->load();

        unset($settings[$key]);

        $this->persist($settings);
    }

    /**
     * Every setting, with defaults merged in.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return array_merge(self::DEFAULTS, $this->load());
    }

    /**
     * Discards the request-scoped memo.
     *
     * Required in tests, and after any code path that writes the option outside
     * this class.
     */
    public function flush(): void
    {
        $this->cache = null;
    }

    /**
     * @return array<string, mixed>
     */
    private function load(): array
    {
        if (null !== $this->cache) {
            return $this->cache;
        }

        $stored = get_option(self::OPTION_KEY, []);

        /** @var array<string, mixed> $settings */
        $settings = is_array($stored) ? $stored : [];

        $this->cache = $settings;

        return $settings;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function persist(array $settings): void
    {
        $this->cache = $settings;

        update_option(self::OPTION_KEY, $settings, true);
    }
}
