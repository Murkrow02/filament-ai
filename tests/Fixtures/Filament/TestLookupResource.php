<?php

declare(strict_types=1);

namespace Murkrow\FilamentAi\Tests\Fixtures\Filament;

use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Malzariey\FilamentDaterangepickerFilter\Filters\DateRangeFilter;
use Murkrow\FilamentAi\Agent\Resources\AgentResource;
use Murkrow\FilamentAi\Agent\Resources\InteractsWithAgent;
use Murkrow\FilamentAi\Tests\Fixtures\Filament\Pages\ListTestLookupArticles;
use Murkrow\FilamentAi\Tests\Fixtures\TestArticle;
use Murkrow\FilamentAi\Tests\Fixtures\TestBook;

/**
 * Filters a real panel has and the mapper used to drop: a select that only
 * searches its choices as the user types (no options, no relationship), a
 * relationship select with too many choices to list, and a date range picker
 * from another package.
 */
class TestLookupResource extends Resource implements AgentResource
{
    use InteractsWithAgent;

    protected static ?string $model = TestArticle::class;

    protected static ?string $slug = 'lookup';

    protected static ?string $recordTitleAttribute = 'title';

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')->searchable(),
            ])
            ->filters([
                SelectFilter::make('volume')
                    ->label('Libro')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => TestBook::query()
                        ->where('title', 'like', "%{$search}%")
                        ->limit(10)
                        ->pluck('title', 'id')
                        ->all())
                    ->getOptionLabelUsing(fn ($value): ?string => TestBook::find($value)?->title)
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $query, $id): Builder => $query->where('test_book_id', $id),
                    )),
                SelectFilter::make('book')->label('Volume')->relationship('book', 'title'),
                DateRangeFilter::make('published_on')->label('Pubblicazione'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTestLookupArticles::route('/'),
        ];
    }
}
