<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Settings;

use AutoWashManager\Core\Logging\LogLevel;
use LogicException;

/**
 * Turns a sanitised settings submission into validated values, or into field
 * errors.
 *
 * The narrowest form in the project, because the approved Settings scope is
 * narrow: one enum and one checkbox. It validates exactly those two and produces
 * typed values — a log-level string the logging layer already understands, and a
 * boolean — for the controller to hand to Config.
 *
 * THE LOG LEVEL IS VALIDATED AGAINST THE ENUM THAT CONSUMES IT. LogLevel is the
 * type LoggingProvider reads a stored level back into, so validating with
 * LogLevel::tryFrom() means the form can never accept a value the logging layer
 * would then reject or default away. There is no custom level and no free text.
 *
 * THE UNINSTALL FLAG CANNOT FAIL. A checkbox posts "1" when ticked and nothing
 * when cleared, so absence reads as false — there is no invalid boolean, and this
 * field never produces an error.
 *
 * DELIBERATELY FREE OF WORDPRESS, like every other FormInput: the controller does
 * the unslashing and sanitising, this does the validation. That split is what
 * lets the whole of the settings validation be unit-tested with WordPress
 * unloaded — and it depends only on the Core LogLevel enum, never on Config,
 * because writing settings is the controller's job, not this class's.
 */
final class SettingsFormInput
{
    /**
     * @param array<string, string> $errors Field name => message.
     */
    private function __construct(
        private readonly array $errors,
        private readonly ?string $logLevel,
        private readonly bool $deleteDataOnUninstall,
    ) {
    }

    /**
     * @param array<string, string> $input Already sanitised.
     */
    public static function fromSubmission(array $input): self
    {
        $errors   = [];
        $logLevel = self::parseLogLevel($input, $errors);

        return new self(
            $errors,
            $logLevel,
            self::checkbox($input, 'delete_data_on_uninstall'),
        );
    }

    public function isValid(): bool
    {
        return $this->errors === [];
    }

    /**
     * @return array<string, string>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * The validated log level, as the string the logging layer stores.
     */
    public function logLevel(): string
    {
        return $this->logLevel ?? throw new LogicException('No log level; check isValid() first.');
    }

    public function deleteDataOnUninstall(): bool
    {
        return $this->deleteDataOnUninstall;
    }

    // -----------------------------------------------------------------------
    // Field readers
    // -----------------------------------------------------------------------

    /**
     * @param array<string, string> $input
     * @param array<string, string> $errors
     */
    private static function parseLogLevel(array $input, array &$errors): ?string
    {
        $value = trim($input['log_level'] ?? '');

        $level = LogLevel::tryFrom($value);

        if (null === $level) {
            $errors['log_level'] = 'Choose a valid log level.';

            return null;
        }

        return $level->value;
    }

    /**
     * @param array<string, string> $input
     */
    private static function checkbox(array $input, string $key): bool
    {
        return '1' === trim($input[$key] ?? '');
    }
}
