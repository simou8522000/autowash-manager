<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Admin\Settings;

use AutoWashManager\Admin\Settings\SettingsFormInput;
use AutoWashManager\Core\Logging\LogLevel;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * The settings form's validation behaviour, tested with WordPress unloaded.
 *
 * Same split as every other FormInput suite: the controller sanitises $_POST,
 * this class validates. The weight is on the log level — the one field that can be
 * invalid — and on the checkbox reading absence as false, because an unticked
 * checkbox posts nothing and must not be mistaken for "on".
 *
 * @covers \AutoWashManager\Admin\Settings\SettingsFormInput
 */
final class SettingsFormInputTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Valid submissions
    // ---------------------------------------------------------------------

    public function testAValidSubmissionExposesBothValues(): void
    {
        $form = SettingsFormInput::fromSubmission([
            'log_level'                => 'error',
            'delete_data_on_uninstall' => '1',
        ]);

        $this->assertTrue($form->isValid());
        $this->assertSame('error', $form->logLevel());
        $this->assertTrue($form->deleteDataOnUninstall());
    }

    public function testEveryLogLevelTheLoggerAcceptsIsValidHere(): void
    {
        // The form must accept exactly the levels the logging layer understands —
        // no more, no fewer — so it is checked against the enum itself.
        foreach (LogLevel::cases() as $level) {
            $form = SettingsFormInput::fromSubmission(['log_level' => $level->value]);

            $this->assertTrue($form->isValid(), sprintf('"%s" must be accepted.', $level->value));
            $this->assertSame($level->value, $form->logLevel());
        }
    }

    // ---------------------------------------------------------------------
    // Log level validation
    // ---------------------------------------------------------------------

    public function testAnUnknownLogLevelIsRejected(): void
    {
        foreach (['verbose', 'trace', 'WARNING', '', 'warn'] as $bad) {
            $form = SettingsFormInput::fromSubmission(['log_level' => $bad]);

            $this->assertFalse($form->isValid(), sprintf('"%s" must be refused.', $bad));
            $this->assertArrayHasKey('log_level', $form->errors());
        }
    }

    public function testAnAbsentLogLevelIsRejected(): void
    {
        $form = SettingsFormInput::fromSubmission([]);

        $this->assertFalse($form->isValid());
        $this->assertArrayHasKey('log_level', $form->errors());
    }

    public function testAnInvalidFormRefusesToHandOverTheLogLevel(): void
    {
        $this->expectException(LogicException::class);

        SettingsFormInput::fromSubmission(['log_level' => 'nonsense'])->logLevel();
    }

    // ---------------------------------------------------------------------
    // Uninstall checkbox
    // ---------------------------------------------------------------------

    public function testAnUncheckedUninstallBoxReadsAsFalse(): void
    {
        // A cleared checkbox posts nothing, so absence must be false — never the
        // dangerous default of deleting everything.
        $form = SettingsFormInput::fromSubmission(['log_level' => 'warning']);

        $this->assertTrue($form->isValid());
        $this->assertFalse($form->deleteDataOnUninstall());
    }

    public function testAnEmptyUninstallValueReadsAsFalse(): void
    {
        $form = SettingsFormInput::fromSubmission([
            'log_level'                => 'warning',
            'delete_data_on_uninstall' => '',
        ]);

        $this->assertFalse($form->deleteDataOnUninstall());
    }

    public function testOnlyTheCanonicalCheckedValueEnablesUninstallDeletion(): void
    {
        // The checkbox posts exactly "1" when ticked. Anything else — a stray
        // "on", "true", "0" — is not the checked value and must not enable a
        // destructive operation.
        foreach (['on', 'true', 'yes', '0', 'false'] as $notChecked) {
            $form = SettingsFormInput::fromSubmission([
                'log_level'                => 'warning',
                'delete_data_on_uninstall' => $notChecked,
            ]);

            $this->assertFalse(
                $form->deleteDataOnUninstall(),
                sprintf('"%s" must not enable deletion.', $notChecked)
            );
        }
    }

    public function testTheCheckboxIsAvailableEvenWhenTheLogLevelIsInvalid(): void
    {
        // The boolean never fails, so it is readable regardless of the log level —
        // though the controller writes nothing while the form is invalid.
        $form = SettingsFormInput::fromSubmission([
            'log_level'                => 'nonsense',
            'delete_data_on_uninstall' => '1',
        ]);

        $this->assertFalse($form->isValid());
        $this->assertTrue($form->deleteDataOnUninstall());
    }

    // ---------------------------------------------------------------------
    // Structural
    // ---------------------------------------------------------------------

    public function testTheFormNeverWritesAndHasNoConfigDependency(): void
    {
        // Validation only: it exposes values, it does not persist them, and it
        // does not know about Config.
        foreach (['save', 'persist', 'write', 'toConfig'] as $method) {
            $this->assertFalse(
                method_exists(SettingsFormInput::class, $method),
                sprintf('%s() must not exist on the settings form.', $method)
            );
        }
    }
}
