<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Support;

use PDO;

/**
 * Decides which database the integration suite runs against, and connects to it.
 *
 * WHY THIS EXISTS. FakeWpdb opened `sqlite::memory:` in its constructor, with no
 * seam. That one hard-coded string is the reason the migrations had never
 * executed against the engine they are written for: CI could provision MySQL,
 * and the suite would still quietly run on SQLite.
 *
 * SELECTION IS BY PRESENCE, NOT BY FLAG. MySQL is used when AWM_TEST_DB_NAME is
 * set and non-empty; otherwise SQLite. There is no "use mysql = true" switch,
 * because a switch can be on while the credentials are absent — and the failure
 * mode of that is a suite that looks configured and is not. Connection details
 * present means connection details are used.
 *
 * SQLITE REMAINS THE DEFAULT, deliberately. A developer with no MySQL server
 * runs `composer qa` and gets the same green suite as before. MySQL is what CI
 * adds, not what everyone must install.
 *
 * The environment is injected rather than read directly so that the selection
 * rule — the part most likely to be wrong — is unit-testable without a server.
 */
final readonly class TestDatabase
{
    public const DRIVER_MYSQL  = 'mysql';
    public const DRIVER_SQLITE = 'sqlite';

    private function __construct(
        public string $driver,
        public string $dsn,
        public string $user,
        public string $password,
    ) {
    }

    public static function fromEnvironment(): self
    {
        return self::fromArray([
            'AWM_TEST_DB_NAME'     => self::env('AWM_TEST_DB_NAME'),
            'AWM_TEST_DB_HOST'     => self::env('AWM_TEST_DB_HOST'),
            'AWM_TEST_DB_PORT'     => self::env('AWM_TEST_DB_PORT'),
            'AWM_TEST_DB_USER'     => self::env('AWM_TEST_DB_USER'),
            'AWM_TEST_DB_PASSWORD' => self::env('AWM_TEST_DB_PASSWORD'),
        ]);
    }

    /**
     * @param array<string, string> $environment
     */
    public static function fromArray(array $environment): self
    {
        $name = trim($environment['AWM_TEST_DB_NAME'] ?? '');

        if ('' === $name) {
            // In-memory, so every connection is its own empty database and no
            // test can see another's rows.
            return new self(self::DRIVER_SQLITE, 'sqlite::memory:', '', '');
        }

        $host = trim($environment['AWM_TEST_DB_HOST'] ?? '') ?: '127.0.0.1';
        $port = trim($environment['AWM_TEST_DB_PORT'] ?? '') ?: '3306';

        return new self(
            self::DRIVER_MYSQL,
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $name),
            trim($environment['AWM_TEST_DB_USER'] ?? '') ?: 'root',
            $environment['AWM_TEST_DB_PASSWORD'] ?? ''
        );
    }

    public function isMySql(): bool
    {
        return self::DRIVER_MYSQL === $this->driver;
    }

    public function connect(): PDO
    {
        $pdo = new PDO($this->dsn, $this->user, $this->password);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        if ($this->isMySql()) {
            // Strict mode is what production hosts increasingly default to, and
            // it is the mode that turns a silently truncated column into an
            // error. Testing under the lenient mode would hide exactly the
            // class of bug this suite exists to catch.
            $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");

            return $pdo;
        }

        // SQLite honours foreign keys only when asked; harmless for this suite.
        $pdo->exec('PRAGMA foreign_keys = ON');

        return $pdo;
    }

    private static function env(string $key): string
    {
        $value = getenv($key);

        return false === $value ? '' : $value;
    }
}
