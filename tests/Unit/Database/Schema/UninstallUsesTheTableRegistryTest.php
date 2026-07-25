<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Database\Schema;

use AutoWashManager\Database\Schema\Tables;
use PHPUnit\Framework\TestCase;

/**
 * The uninstaller derives its table list instead of keeping one.
 *
 * WHY THIS IS A SOURCE-LEVEL TEST. uninstall.php cannot be executed here: it
 * exits unless WP_UNINSTALL_PLUGIN is defined, and defining it would run a file
 * whose job is to drop tables. So the file is read rather than run.
 *
 * That is not a weak substitute for the real assertion — the real assertion is
 * TableRegistryIntegrationTest, which proves the registry matches the database.
 * This test guards the other half: that the uninstaller actually CONSULTS the
 * registry. Without it, someone could reintroduce a literal list tomorrow, the
 * registry test would still pass, and the drift would be back with nothing
 * failing.
 *
 * @covers \AutoWashManager\Database\Schema\Tables
 */
final class UninstallUsesTheTableRegistryTest extends TestCase
{
    public function testTheUninstallerReadsTheRegistry(): void
    {
        $this->assertStringContainsString(
            'Tables::all()',
            $this->uninstallSource(),
            'uninstall.php must ask the registry which tables the plugin owns.'
        );
    }

    /**
     * @dataProvider tableBasenames
     */
    public function testTheUninstallerKeepsNoTableNamesOfItsOwn(string $basename): void
    {
        // The exact defect this replaces: a hand-kept list that said
        // `service_items` and omitted `services`, `staff` and `wash_bays`.
        //
        // Matching on the quoted literal is deliberate. Bare substrings would
        // collide with option and hook names that legitimately end in the same
        // word — 'awm_settings', 'awm_prune_logs', 'awm_manage_bookings' — none
        // of which is a table name.
        $this->assertStringNotContainsString(
            sprintf("'%s'", $basename),
            $this->uninstallSource(),
            sprintf(
                'uninstall.php names the table "%s" directly. That is a second list, and a second '
                . 'list is what drifted.',
                $basename
            )
        );
    }

    public function testTheAutoloaderIsLoadedDefensively(): void
    {
        // The registry lives behind the autoloader, which uninstall must load
        // itself — but only if it is there. A bare require would fatal an
        // uninstall on an installation whose vendor directory is gone.
        $source = $this->uninstallSource();

        $this->assertStringContainsString('vendor/autoload.php', $source);
        $this->assertStringContainsString('file_exists(', $source);
    }

    public function testTheOrphanSettingsTableIsGoneFromTheRegistry(): void
    {
        // It had a constant, an accessor and an entry in all(), and no migration,
        // repository or mapper anywhere. Settings live in the `awm_settings`
        // option, not a table.
        $this->assertFalse(
            defined(Tables::class . '::SETTINGS'),
            'Tables::SETTINGS names a table nothing creates.'
        );

        $this->assertFalse(
            method_exists(Tables::class, 'settings'),
            'Tables::settings() resolves a table nothing creates.'
        );
    }

    /**
     * The plugin-owned table names, without prefix or marker, derived from the
     * registry rather than restated.
     *
     * @return list<array{string}>
     */
    public static function tableBasenames(): array
    {
        $reflection = new \ReflectionClass(Tables::class);

        $basenames = [];

        foreach ($reflection->getConstants() as $name => $value) {
            if ('MARKER' === $name || !is_string($value)) {
                continue;
            }

            $basenames[] = [$value];
        }

        return $basenames;
    }

    private function uninstallSource(): string
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/uninstall.php');

        $this->assertIsString($source, 'uninstall.php must be readable.');

        return $source;
    }
}
