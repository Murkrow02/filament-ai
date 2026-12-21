<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Murkrow\FilamentAi\Agent\Resources\AgentQuery;
use Murkrow\FilamentAi\Agent\Resources\AgentTools;
use Murkrow\FilamentAi\Agent\Resources\ResourceInspector;
use Murkrow\FilamentAi\Agent\Resources\Tools\ListRecordsTool;
use Murkrow\FilamentAi\Agent\Resources\Tools\ViewRecordTool;
use Murkrow\FilamentAi\Tests\Fixtures\Filament\TestCatalogueResource;
use Murkrow\FilamentAi\Tests\Fixtures\Filament\TestDraftResource;
use Murkrow\FilamentAi\Tests\Fixtures\TestArticle;

/*
 * Found in a laundry panel: deliveries, pickups and washings are three
 * resources over one Movement model, each table narrowing with its own
 * ->query(). The agent started from getEloquentQuery(), so "how many
 * deliveries" counted every movement there was.
 */

function draftTool(string $tool): ListRecordsTool|ViewRecordTool
{
    $blueprint = app(ResourceInspector::class)->inspect(TestDraftResource::class, new AgentTools(TestDraftResource::class));

    return new $tool($blueprint);
}

beforeEach(function (): void {
    $this->zeta = TestArticle::create(['title' => 'Zeta', 'status' => 'draft', 'code' => 'Z']);
    $this->alpha = TestArticle::create(['title' => 'Alpha', 'status' => 'draft', 'code' => 'A']);
    $this->published = TestArticle::create(['title' => 'Published', 'status' => 'published', 'code' => 'P']);
    $this->hidden = TestArticle::create(['title' => 'Hidden', 'status' => 'draft', 'code' => 'HIDDEN']);
});

it('lists the rows the table lists, in its order', function (): void {
    $result = json_decode(draftTool(ListRecordsTool::class)->handle(new Request([])), true, flags: JSON_THROW_ON_ERROR);

    expect($result['total'])->toBe(2)
        ->and(array_column($result['records'], 'title'))->toBe(['Alpha', 'Zeta']);
});

it('sorts by a column over the table\'s own order', function (): void {
    $result = json_decode(draftTool(ListRecordsTool::class)->handle(new Request(['sort' => 'title', 'direction' => 'desc'])), true, flags: JSON_THROW_ON_ERROR);

    expect(array_column($result['records'], 'title'))->toBe(['Zeta', 'Alpha']);
});

it('reads no record the table does not list', function (): void {
    expect(draftTool(ViewRecordTool::class)->handle(new Request(['id' => (string) $this->published->id])))->toStartWith('Error:')
        ->and(draftTool(ViewRecordTool::class)->handle(new Request(['id' => (string) $this->alpha->id])))->toContain('Alpha');
});

it('keeps getEloquentQuery() for a table that sets no query of its own', function (): void {
    expect(app(ResourceInspector::class)->tableQuery(TestCatalogueResource::class))->toBeNull()
        ->and(AgentQuery::for(TestCatalogueResource::class)->count())->toBe(4);
});
