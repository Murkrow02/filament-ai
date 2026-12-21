<?php

declare(strict_types=1);

namespace Murkrow\FilamentAi\Tests\Fixtures\Filament;

use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Murkrow\FilamentAi\Agent\Resources\AgentResource;
use Murkrow\FilamentAi\Agent\Resources\InteractsWithAgent;
use Murkrow\FilamentAi\Tests\Fixtures\Filament\Pages\ListTestDrafts;
use Murkrow\FilamentAi\Tests\Fixtures\TestArticle;

/**
 * One of several resources over the same model: its table lists its own kind
 * of row with `->query()` and `modifyQueryUsing()`, and its own order, while
 * getEloquentQuery() is left as it comes.
 */
class TestDraftResource extends Resource implements AgentResource
{
    use InteractsWithAgent;

    protected static ?string $model = TestArticle::class;

    protected static ?string $slug = 'drafts';

    protected static ?string $recordTitleAttribute = 'title';

    public static function table(Table $table): Table
    {
        return $table
            ->query(TestArticle::query()->where('status', 'draft')->orderBy('title'))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('code', '!=', 'HIDDEN'))
            ->columns([
                TextColumn::make('title')->searchable()->sortable(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTestDrafts::route('/'),
        ];
    }
}
