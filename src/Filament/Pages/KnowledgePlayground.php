<?php

declare(strict_types=1);

namespace Murkrow\FilamentAi\Filament\Pages;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Murkrow\FilamentAi\Contracts\Retriever;
use Murkrow\FilamentAi\Data\RetrievalOptions;
use Murkrow\FilamentAi\Filament\Concerns\HasAiNavigation;
use Murkrow\FilamentAi\Sources\SourceRegistry;
use Throwable;

/**
 * Ask the knowledge base a question and see exactly what it retrieves: the
 * passages the assistant's search_knowledge would read, with their score,
 * rank and the page they came from. Retrieval only: no model is called.
 */
class KnowledgePlayground extends Page
{
    use HasAiNavigation;

    protected static string|null|\BackedEnum $navigationIcon = 'heroicon-o-beaker';

    protected static ?string $title = 'Playground';

    protected string $view = 'filament-ai::filament.pages.playground';

    /**
     * @var array<string, mixed>
     */
    public array $data = [];

    public ?string $error = null;

    /**
     * @var array<int, array<string, mixed>>
     */
    public array $passages = [];

    /**
     * @var array<string, mixed>
     */
    public array $diagnostics = [];

    public bool $running = false;

    public static function getSlug(?\Filament\Panel $panel = null): string
    {
        return static::aiSlug('playground');
    }

    public static function getNavigationSort(): ?int
    {
        return (int) config('filament-ai.filament.navigation_sort', 90) + 2;
    }

    public function mount(): void
    {
        abort_unless(static::canAccessAi(), 403);

        $this->form->fill([
            'question' => '',
            'top_k' => (int) config('filament-ai.retrieval.top_k', 8),
            'min_score' => (float) config('filament-ai.retrieval.min_score', 0.25),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make()
                    ->schema([
                        Textarea::make('question')
                            ->label('Question')
                            ->rows(3)
                            ->required()
                            ->placeholder('Ask a full question. Retrieval works considerably better on sentences than on keywords.')
                            ->hintIcon(Heroicon::QuestionMarkCircle, tooltip: 'The natural-language question sent to the retriever. Full sentences retrieve better than bare keywords.'),

                        Grid::make(3)->schema([
                            Select::make('sources')
                                ->label('Sources')
                                ->multiple()
                                ->options(fn (): array => app(SourceRegistry::class)->options())
                                ->placeholder('All')
                                ->hintIcon(Heroicon::QuestionMarkCircle, tooltip: 'Restrict retrieval to these knowledge sources. Leave empty to search across all configured sources.'),

                            TextInput::make('top_k')
                                ->label('Passages')
                                ->numeric()
                                ->minValue(1)
                                ->maxValue(30)
                                ->hintIcon(Heroicon::QuestionMarkCircle, tooltip: 'Maximum number of passages to retrieve.'),

                            TextInput::make('min_score')
                                ->label('Minimum score')
                                ->numeric()
                                ->step(0.01)
                                ->minValue(0)
                                ->maxValue(1)
                                ->hintIcon(Heroicon::QuestionMarkCircle, tooltip: 'Similarity score threshold (0-1). Passages scoring below this are discarded before ranking.'),
                        ]),
                    ]),
            ]);
    }

    public function run(): void
    {
        abort_unless(static::canAccessAi(), 403);

        $state = $this->form->getState();
        $question = trim((string) ($state['question'] ?? ''));

        $this->reset(['passages', 'diagnostics', 'error']);

        if ($question === '') {
            return;
        }

        $this->running = true;

        $retrieval = new RetrievalOptions(
            sourceKeys: empty($state['sources']) ? null : array_values((array) $state['sources']),
            topK: isset($state['top_k']) ? (int) $state['top_k'] : null,
            minScore: isset($state['min_score']) ? (float) $state['min_score'] : null,
        );

        try {
            $result = app(Retriever::class)->retrieve($question, $retrieval);

            $this->passages = $result->chunks->values()->map(static fn ($chunk, $index): array => [
                'marker' => $index + 1,
                'label' => ($chunk->documentTitle ?? $chunk->externalId).' - '.$chunk->positionStart.'-'.$chunk->positionEnd,
                'score' => round($chunk->score, 4),
                'position_start' => $chunk->positionStart,
                'position_end' => $chunk->positionEnd,
                'content' => $chunk->content,
                'url' => $chunk->url,
                'used' => false,
            ])->all();

            $this->diagnostics = [
                'retrieval' => $result->timings,
                'candidates_examined' => $result->candidatesExamined,
            ];
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();

            Notification::make()
                ->title('The query failed')
                ->body($exception->getMessage())
                ->danger()
                ->send();
        } finally {
            $this->running = false;
        }
    }
}
