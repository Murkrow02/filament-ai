<?php

declare(strict_types=1);

namespace Murkrow\FilamentAi\Agent\Resources;

use Closure;
use Filament\Tables\Filters\BaseFilter;
use Illuminate\Support\Str;

/**
 * One of the table's filters, as list tool arguments.
 *
 * The filter object itself is carried along: narrowing is done by handing the
 * value back to Filament's own `apply()`, so a relationship filter, a scope or
 * a custom query callback behaves exactly as it does in the table instead of
 * being re-implemented as SQL here.
 *
 * Three shapes: a select (ENUM or TEXT, one argument), a yes/no (BOOLEAN: a
 * ternary filter, or a plain toggle filter that only narrows when true), and
 * a filter with its own form (FORM: one argument per supported field).
 *
 * A TEXT select has too many choices to list (or searches them as the user
 * types). With a lookup it takes the record's key or a name: a name is looked
 * up the way the filter's own search does, and must match exactly one record.
 */
final readonly class FilterBlueprint
{
    public const ENUM = 'enum';

    public const BOOLEAN = 'boolean';

    public const TEXT = 'text';

    public const FORM = 'form';

    /**
     * @param  array<string, string>|null  $options  value => label
     * @param  bool  $toggle  a plain filter whose only state is "active"
     * @param  list<FilterField>  $fields  the form's fields, for FORM
     */
    public function __construct(
        public string $name,
        public string $label,
        public string $type,
        public BaseFilter $filter,
        public ?array $options = null,
        public bool $multiple = false,
        public bool $toggle = false,
        public array $fields = [],
        public ?Closure $lookup = null,
    ) {}

    /**
     * The argument names this filter adds to the list tool.
     *
     * @return list<string>
     */
    public function arguments(): array
    {
        return $this->type === self::FORM
            ? array_map(static fn (FilterField $field): string => $field->argument, $this->fields)
            : [$this->name];
    }

    /**
     * The filter state built from the tool's arguments, or null when none of
     * them was given (or a toggle was given as false): the filter then does
     * not run at all.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>|null
     */
    public function stateFrom(array $arguments): ?array
    {
        if ($this->type === self::FORM) {
            $state = [];

            foreach ($this->fields as $field) {
                $value = $arguments[$field->argument] ?? null;

                if ($value !== null && $value !== '' && $value !== []) {
                    $value = $field->toState($value);

                    if ($value !== null) {
                        data_set($state, $field->statePath, $value);
                    }
                }
            }

            return $state === [] ? null : $state;
        }

        $value = $arguments[$this->name] ?? null;

        if ($value === null) {
            return null;
        }

        if ($this->toggle) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? ['isActive' => true] : null;
        }

        return $this->state($this->lookup === null ? $value : $this->resolve($value));
    }

    /**
     * A name given for a key, looked up: the key it names.
     *
     * Digits, UUIDs and ULIDs are taken as keys as they are. Anything else must
     * match one record -- one search result, or one result whose label is the
     * name exactly -- else the model is told what matched instead of getting
     * the rows of a record nobody meant.
     *
     * @throws FilterLookupException
     */
    public function resolve(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->resolve($item), $value);
        }

        if (! is_string($value) || $this->lookup === null) {
            return $value;
        }

        $term = trim($value);

        if ($term === '' || ctype_digit($term) || Str::isUuid($term) || Str::isUlid($term)) {
            return $term;
        }

        $matches = [];

        foreach ((array) ($this->lookup)($term) as $key => $label) {
            $matches[(string) $key] = strip_tags((string) $label);
        }

        if (count($matches) > 1) {
            $exact = array_filter($matches, static fn (string $label): bool => mb_strtolower(trim($label)) === mb_strtolower($term));
            $matches = count($exact) === 1 ? $exact : $matches;
        }

        if ($matches === []) {
            throw new FilterLookupException("no {$this->label} matches \"{$term}\". Look it up with its own list tool, then pass its id.");
        }

        if (count($matches) > 1) {
            throw new FilterLookupException("\"{$term}\" matches several {$this->label}: ".self::choices(array_slice($matches, 0, 10, true)).'. Pass the id of the one meant.');
        }

        return (string) array_key_first($matches);
    }

    /**
     * The state shape Filament's filters read: a select keeps one `value`, a
     * multiple select keeps `values`.
     */
    public function state(mixed $value): array
    {
        return $this->multiple
            ? ['values' => array_values((array) $value)]
            : ['value' => $value];
    }

    public function description(): string
    {
        $description = $this->label;

        if ($this->toggle) {
            return $description.'. Pass true to keep only these records.';
        }

        if ($this->options !== null && $this->options !== []) {
            $description .= '. One of: '.self::choices($this->options);
        } elseif ($this->type === self::TEXT) {
            $description .= $this->lookup === null
                ? ': the record\'s id'
                : ($this->multiple ? ': ids, or names to look up' : ': its id, or a name to look up');
        }

        return $description.'.';
    }

    /**
     * @param  array<string, string>  $options
     */
    public static function choices(array $options): string
    {
        $choices = [];

        foreach ($options as $value => $label) {
            $choices[] = (string) $value === $label ? (string) $value : "{$value} = {$label}";
        }

        return implode(', ', $choices);
    }
}
