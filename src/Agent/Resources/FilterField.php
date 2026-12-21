<?php

declare(strict_types=1);

namespace Murkrow\FilamentAi\Agent\Resources;

use Closure;

/**
 * One field of a filter's own form, as a list tool argument.
 *
 * A filter like "sold between" keeps its state in fields it declares itself
 * (`from`, `until`); each becomes an argument of its own, named after the
 * filter, and its value is put back at the field's state path before the
 * filter's query runs.
 *
 * A field that keeps its state in a shape of its own (a date range picker
 * storing "01/09/2026 - 30/09/2026") converts the argument with `$toState`.
 */
final readonly class FilterField
{
    public const DATE = 'date';

    public const DATETIME = 'datetime';

    public const STRING = 'string';

    public const NUMBER = 'number';

    public const BOOLEAN = 'boolean';

    public const ENUM = 'enum';

    /** Two dates, `from` and `until`, both included. */
    public const DATE_RANGE = 'date_range';

    /**
     * @param  array<string, string>|null  $options  value => label, for ENUM
     */
    public function __construct(
        public string $argument,
        public string $statePath,
        public string $label,
        public string $type,
        public ?array $options = null,
        public bool $multiple = false,
        public ?Closure $toState = null,
    ) {}

    /**
     * A date range field: the argument is `{from, until}` (YYYY-MM-DD), and
     * $toState builds the field's state from the two dates, in that order. A
     * range given one date only is that single day.
     *
     * @param  Closure(string $from, string $until): mixed  $toState
     */
    public static function dateRange(string $argument, string $statePath, string $label, Closure $toState): self
    {
        return new self($argument, $statePath, $label, self::DATE_RANGE, toState: static function (mixed $value) use ($toState): mixed {
            $from = is_array($value) ? ($value['from'] ?? null) : null;
            $until = is_array($value) ? ($value['until'] ?? null) : null;

            if (blank($from) && blank($until)) {
                return null;
            }

            return $toState((string) ($from ?: $until), (string) ($until ?: $from));
        });
    }

    /**
     * The argument's value, as the field keeps it.
     */
    public function toState(mixed $value): mixed
    {
        return $this->toState === null ? $value : ($this->toState)($value);
    }

    public function description(): string
    {
        $description = $this->label;

        $description .= match ($this->type) {
            self::DATE => ' (YYYY-MM-DD)',
            self::DATETIME => ' (YYYY-MM-DD HH:MM)',
            self::DATE_RANGE => ': "from" and "until" (YYYY-MM-DD), both included; the same date twice for one day',
            default => '',
        };

        if ($this->options !== null && $this->options !== []) {
            $description .= '. One of: '.FilterBlueprint::choices($this->options);
        }

        return $description.'.';
    }
}
