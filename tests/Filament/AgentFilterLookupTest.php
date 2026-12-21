<?php

declare(strict_types=1);

use Filament\Forms\Components\Field;
use Laravel\Ai\Tools\Request;
use Murkrow\FilamentAi\Agent\Resources\AgentTools;
use Murkrow\FilamentAi\Agent\Resources\FilterBlueprint;
use Murkrow\FilamentAi\Agent\Resources\FilterField;
use Murkrow\FilamentAi\Agent\Resources\ResourceBlueprint;
use Murkrow\FilamentAi\Agent\Resources\ResourceInspector;
use Murkrow\FilamentAi\Agent\Resources\TableFilterMapper;
use Murkrow\FilamentAi\Agent\Resources\Tools\ListRecordsTool;
use Murkrow\FilamentAi\Tests\Fixtures\Filament\TestLookupResource;
use Murkrow\FilamentAi\Tests\Fixtures\TestArticle;
use Murkrow\FilamentAi\Tests\Fixtures\TestBook;

/*
 * Found in a laundry's panel: "deliveries of customer CAROLINA" had no
 * argument at all. Its customer filter only searched customers as the user
 * typed (no options, no relationship) and its date filter was another
 * package's range picker, so the mapper dropped both, and the assistant
 * offered to page through 6,590 deliveries by hand.
 */

function lookupBlueprint(): ResourceBlueprint
{
    return app(ResourceInspector::class)->inspect(TestLookupResource::class, new AgentTools(TestLookupResource::class));
}

function lookupFilter(string $name): ?FilterBlueprint
{
    return collect(lookupBlueprint()->filters)->firstWhere('name', $name);
}

function listLookup(array $arguments = []): string
{
    return (new ListRecordsTool(lookupBlueprint()))->handle(new Request($arguments));
}

/**
 * @return list<string>
 */
function lookupTitles(array $arguments): array
{
    $result = listLookup($arguments);

    expect($result)->not->toStartWith('Error:');

    return array_column(json_decode($result, true, flags: JSON_THROW_ON_ERROR)['records'], 'title');
}

beforeEach(function (): void {
    $this->linen = TestBook::create(['title' => 'Camicia lino']);
    $this->linenDress = TestBook::create(['title' => 'Abito lino']);
    $this->denim = TestBook::create(['title' => 'Jeans']);

    TestArticle::create(['title' => 'Camicia M', 'status' => 'draft', 'test_book_id' => $this->linen->id, 'published_on' => '2026-09-03']);
    TestArticle::create(['title' => 'Abito S', 'status' => 'draft', 'test_book_id' => $this->linenDress->id, 'published_on' => '2026-08-20']);
    TestArticle::create(['title' => 'Jeans XL', 'status' => 'draft', 'test_book_id' => $this->denim->id, 'published_on' => '2026-09-15']);
});

afterEach(function (): void {
    TableFilterMapper::flushFieldMappers();
});

describe('a select that only searches its choices', function (): void {
    it('is offered as an id or a name', function (): void {
        $filter = lookupFilter('volume');

        expect($filter->type)->toBe(FilterBlueprint::TEXT)
            ->and($filter->lookup)->not->toBeNull()
            ->and($filter->description())->toBe('Libro: its id, or a name to look up.');
    });

    it('narrows by id, through the filter\'s own query', function (): void {
        expect(lookupTitles(['volume' => (string) $this->denim->id]))->toBe(['Jeans XL']);
    });

    it('narrows by a name that matches one record', function (): void {
        expect(lookupTitles(['volume' => 'jeans']))->toBe(['Jeans XL']);
    });

    it('prefers the exact name among several matches', function (): void {
        TestBook::create(['title' => 'Jeans slim']);

        expect(lookupTitles(['volume' => 'Jeans']))->toBe(['Jeans XL']);
    });

    it('lists the matches instead of guessing between them', function (): void {
        expect(listLookup(['volume' => 'lino']))
            ->toStartWith('Error: "lino" matches several Libro:')
            ->toContain("{$this->linen->id} = Camicia lino", "{$this->linenDress->id} = Abito lino");
    });

    it('says so when a name matches nothing', function (): void {
        expect(listLookup(['volume' => 'seta']))->toStartWith('Error: no Libro matches "seta"');
    });
});

describe('a relationship select with too many choices to list', function (): void {
    beforeEach(function (): void {
        foreach (range(1, 100) as $i) {
            TestBook::create(['title' => "Volume {$i}"]);
        }
    });

    it('takes an id or a name', function (): void {
        $filter = lookupFilter('book');

        expect($filter->type)->toBe(FilterBlueprint::TEXT)
            ->and($filter->description())->toBe('Volume: its id, or a name to look up.')
            ->and(lookupTitles(['book' => 'Camicia lino']))->toBe(['Camicia M'])
            ->and(lookupTitles(['book' => (string) $this->linenDress->id]))->toBe(['Abito S']);
    });

    it('takes a name with LIKE wildcards literally', function (): void {
        expect(listLookup(['book' => '%']))->toStartWith('Error: no Volume matches "%"');
    });
});

describe('a date range picker from another package', function (): void {
    it('is offered as from and until', function (): void {
        $filter = lookupFilter('published_on');
        $schema = (new ListRecordsTool(lookupBlueprint()))->schema(new \Illuminate\JsonSchema\JsonSchemaTypeFactory);

        expect($filter->type)->toBe(FilterBlueprint::FORM)
            ->and($filter->fields[0]->type)->toBe(FilterField::DATE_RANGE)
            ->and(array_keys($schema['published_on']->toArray()['properties']))->toBe(['from', 'until']);
    });

    it('narrows through the picker\'s own filter', function (): void {
        expect(lookupTitles(['published_on' => ['from' => '2026-09-01', 'until' => '2026-09-30']]))
            ->toEqualCanonicalizing(['Camicia M', 'Jeans XL'])
            ->and(lookupTitles(['published_on' => ['from' => '2026-08-20']]))->toBe(['Abito S']);
    });

    it('answers an unreadable date with an error, not unfiltered rows', function (): void {
        expect(listLookup(['published_on' => ['from' => 'settembre', 'until' => 'ottobre']]))->toStartWith('Error:');
    });
});

it('describes a field from any package with a registered mapper', function (): void {
    TableFilterMapper::mapFieldUsing(
        \Malzariey\FilamentDaterangepickerFilter\Fields\DateRangePicker::class,
        fn (Field $field, string $argument, string $label): FilterField => new FilterField($argument, $field->getName(), 'Custom', FilterField::STRING),
    );

    expect(lookupFilter('published_on')->fields[0]->label)->toBe('Custom');
});
