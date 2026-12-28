<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Enum;

/**
 * Options of the commands, described alike by the standalone help and the framework commands.
 */
enum RunOptionEnum: string
{
    case Config = 'config';
    case Exclude = 'exclude';
    case Format = 'format';
    case Check = 'check';
    case Overwrite = 'overwrite';

    /**
     * Describes what the option does.
     *
     * @return string Text without a final full stop.
     */
    public function description(): string
    {
        return match ($this) {
            self::Config => 'Configuration file; phpverify.json is used when it exists',
            self::Exclude => 'Path or pattern to leave out',
            self::Format => 'Report format: text or json',
            self::Check => 'Report files that are missing or not up to date without writing any',
            self::Overwrite => 'Test file to replace although it was edited or not generated',
        };
    }

    /**
     * Returns the option as it is written, with a placeholder for its value.
     *
     * @return string Option such as `--config=FILE`.
     */
    public function form(): string
    {
        return "--{$this->value}" . match ($this) {
            self::Config, self::Overwrite => '=FILE',
            self::Exclude => '=PATH',
            self::Format => '=' . implode('|', array_column(ReportFormat::cases(), 'value')),
            self::Check => '',
        };
    }

    /**
     * Tells whether the option needs a value.
     *
     * @return bool False for flags.
     */
    public function hasValue(): bool
    {
        return $this !== self::Check;
    }

    /**
     * Tells whether every use of the option counts, not only the last one.
     *
     * @return bool True for lists.
     */
    public function isRepeatable(): bool
    {
        return $this === self::Exclude || $this === self::Overwrite;
    }
}
