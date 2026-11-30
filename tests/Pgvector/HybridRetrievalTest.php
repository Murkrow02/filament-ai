<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Murkrow\FilamentAi\Events\DocumentIngested;
use Murkrow\FilamentAi\Jobs\RefreshLexicalStatisticsJob;
use Murkrow\FilamentAi\Models\Document;
use Murkrow\FilamentAi\Contracts\LanguageModel;
use Murkrow\FilamentAi\Contracts\Reranker;
use Murkrow\FilamentAi\Contracts\Retriever;
use Murkrow\FilamentAi\Data\RetrievalOptions;
use Murkrow\FilamentAi\Data\VectorQuery;
use Murkrow\FilamentAi\Facades\FilamentAi;
use Murkrow\FilamentAi\Retrieval\Lexical\TsVectorLexicalSearch;
use Murkrow\FilamentAi\Reranking\RerankerManager;
use Murkrow\FilamentAi\Support\FullText;
use Murkrow\FilamentAi\Support\Tables;
use Murkrow\FilamentAi\Tests\Fixtures\TestBook;

function seedHybridLibrary(): void
{
    $texts = [
        // Seeded last so it has the highest id: ranking it first has to come
        // from the score, not from the tie-break.
        'Cronaca del porto' => 'Le barche rientrarono al porto dopo la tempesta. I pescatori scaricarono le reti sulla spiaggia della città.',
        'Guida della città' => 'La città conserva le antiche mura e una cattedrale dedicata al santo patrono.',
        'Il conto di Giovanni' => 'Le sorelle dissero a Giovanni di andare da Nicola il beccaio e farsi dare mezzo rotolo di trippa.',
    ];

    foreach ($texts as $title => $content) {
        TestBook::create(['title' => $title])->pages()->create(['number' => 1, 'content' => $content]);
    }

    FilamentAi::ingestSync('books');
}

function titles($result): array
{
    return $result->chunks->pluck('documentTitle')->all();
}

it('stores an indexed tsvector column', function (): void {
    $index = DB::selectOne(
        'SELECT indexdef FROM pg_indexes WHERE tablename = ? AND indexdef ILIKE ?',
        [Tables::chunks(), '%USING gin%'],
    );

    expect(FullText::installed(DB::connection()))->toBeTrue()
        ->and($index->indexdef)->toContain(FullText::COLUMN);
});

it('finds a chunk that matches only some of the words, rarest first', function (): void {
    seedHybridLibrary();

    $ids = (new TsVectorLexicalSearch)->candidates('la città del beccaio', new VectorQuery(vector: []), 10);
    $first = DB::table(Tables::chunks())->where('id', $ids[0])->value('content');

    expect($ids)->toHaveCount(3)
        ->and($first)->toContain('beccaio');
});

it('ranks the same from the word statistics as from live counts', function (): void {
    seedHybridLibrary();

    $live = (new TsVectorLexicalSearch)->candidates('la città del beccaio', new VectorQuery(vector: []), 10);

    $words = FullText::refreshStatistics(DB::connection());
    $stored = (new TsVectorLexicalSearch)->candidates('la città del beccaio', new VectorQuery(vector: []), 10);

    expect($words)->toBeGreaterThan(10)
        ->and(DB::table(Tables::lexemes())->where('word', 'beccai')->value('ndoc'))->toBe(1)
        ->and($stored)->toBe($live);
});

it('queues one word recount per import and the recount picks up new words', function (): void {
    seedHybridLibrary();

    // Ingestion runs inside the test's transaction, where a queued job waits
    // for a commit that never comes; call the listener directly instead.
    Queue::fake();
    $document = Document::query()->firstOrFail();

    foreach ([1, 0, 2] as $created) {
        RefreshLexicalStatisticsJob::afterIngestion(new DocumentIngested($document, $created, 0, 0));
    }

    expect(Event::hasListeners(DocumentIngested::class))->toBeTrue();
    Queue::assertPushed(RefreshLexicalStatisticsJob::class, 1);

    (new RefreshLexicalStatisticsJob)->handle();

    expect(DB::table(Tables::lexemes())->where('word', 'beccai')->value('ndoc'))->toBe(1);
});

it('folds accents on both sides', function (): void {
    seedHybridLibrary();

    $ids = (new TsVectorLexicalSearch)->candidates('citta', new VectorQuery(vector: []), 10);

    expect($ids)->toHaveCount(2);
});

function seedBandLibrary(): void
{
    // The music band first, so the old id tie-break would have put it on top.
    foreach (range(1, 6) as $i) {
        TestBook::create(['title' => "Banda {$i}"])->pages()->create([
            'number' => 1,
            'content' => "La banda musicale di Santa Maria suonò in piazza per la festa numero {$i}.",
        ]);
    }

    TestBook::create(['title' => 'Le urne romane'])->pages()->create([
        'number' => 34,
        'content' => "Un'urna è conservata nella solitaria chiesetta di Santa Maria del Bando sul cielo di Atrani.",
    ]);

    TestBook::create(['title' => 'Bando sparso'])->pages()->create([
        'number' => 1,
        'content' => 'Il bando del sindaco fu letto in piazza; Maria lo ascoltò davanti alla chiesa di Santa Lucia.',
    ]);

    FilamentAi::ingestSync('books');
    FullText::refreshStatistics(DB::connection());
}

function lexicalTitles(string $query): array
{
    $ids = (new TsVectorLexicalSearch)->candidates($query, new VectorQuery(vector: []), 10);

    return array_map(
        static fn (int $id): string => (string) DB::table(Tables::chunks().' as c')
            ->join(Tables::documents().' as d', 'd.id', '=', 'c.document_id')
            ->where('c.id', $id)->value('d.title'),
        $ids,
    );
}

it('keeps whole words next to the stems', function (): void {
    seedBandLibrary();

    $index = DB::selectOne(
        'SELECT indexdef FROM pg_indexes WHERE tablename = ? AND indexdef ILIKE ?',
        [Tables::chunks(), '%'.FullText::WORDS_COLUMN.'%'],
    );

    expect(FullText::hasWords(DB::connection()))->toBeTrue()
        ->and($index->indexdef)->toContain('gin')
        ->and(DB::table(Tables::words())->where('word', 'bando')->value('ndoc'))->toBe(2)
        ->and(DB::table(Tables::lexemes())->where('word', 'band')->value('ndoc'))->toBe(8);
});

it('ranks a name as written above words that only share its stem', function (): void {
    seedBandLibrary();

    $titles = lexicalTitles('Santa Maria del Bando');

    expect($titles[0])->toBe('Le urne romane')
        ->and($titles[1])->toBe('Bando sparso')
        ->and($titles)->toContain('Banda 1');
});

it('still finds other forms of a word through its stem', function (): void {
    seedBandLibrary();

    expect(lexicalTitles('bande'))->toHaveCount(8);
});

it('searches the stems alone until the whole words are counted', function (): void {
    seedBandLibrary();
    DB::table(Tables::words())->delete();

    expect(FullText::wordsReady(DB::connection()))->toBeFalse()
        ->and(lexicalTitles('Santa Maria del Bando'))->toHaveCount(8);
});

it('splits elided articles from the word they carry', function (): void {
    expect(TsVectorLexicalSearch::terms("Cosa ordinò dell'ingenuo fanciullo l’ortolano?"))
        ->toBe(['cosa', 'ordinò', 'ingenuo', 'fanciullo', 'ortolano']);
});

it('surfaces a lexical-only hit that the vector score floor would have dropped', function (): void {
    seedHybridLibrary();

    // Fake embeddings are not semantic: nothing clears a 0.99 floor by vector.
    $vectorOnly = app(Retriever::class)->retrieve('beccaio trippa', new RetrievalOptions(minScore: 0.99, hybridDriver: 'null'));
    $hybrid = app(Retriever::class)->retrieve('beccaio trippa', new RetrievalOptions(minScore: 0.99, hybridDriver: 'tsvector'));

    expect($vectorOnly->isEmpty())->toBeTrue()
        ->and(titles($hybrid))->toBe(['Il conto di Giovanni']);
});

it('respects filters on the lexical leg', function (): void {
    seedHybridLibrary();

    $result = app(Retriever::class)->retrieve('beccaio porto', new RetrievalOptions(
        externalIds: [(string) TestBook::query()->where('title', 'Cronaca del porto')->value('id')],
        minScore: 0.99,
        hybridDriver: 'tsvector',
    ));

    expect(titles($result))->toBe(['Cronaca del porto']);
});

it('searches the rewrites of an expanded question too', function (): void {
    seedHybridLibrary();

    app(LanguageModel::class)->respondWith('{"queries": ["Nicola il beccaio e la trippa"]}');

    $result = app(Retriever::class)->retrieve(
        "cosa comprò l'ingenuo fanciullo dal macellaio",
        new RetrievalOptions(minScore: 0.99, hybridDriver: 'tsvector', expand: true),
    );

    expect(titles($result))->toContain('Il conto di Giovanni');
});

it('orders by the reranker and keeps the fused order when it fails', function (): void {
    seedHybridLibrary();

    $manager = app(RerankerManager::class);

    $manager->register('prefers-sea', fn () => new class implements Reranker
    {
        public function score(string $question, array $passages): array
        {
            return array_map(static fn (string $p): float => str_contains($p, 'barche') ? 0.9 : 0.1, $passages);
        }

        public function isAvailable(): bool
        {
            return true;
        }
    });

    $manager->register('broken', fn () => new class implements Reranker
    {
        public function score(string $question, array $passages): array
        {
            throw new RuntimeException('down');
        }

        public function isAvailable(): bool
        {
            return true;
        }
    });

    // Grades nothing apart: every passage 0.
    $manager->register('flat', fn () => new class implements Reranker
    {
        public function score(string $question, array $passages): array
        {
            return array_fill(0, count($passages), 0.0);
        }

        public function isAvailable(): bool
        {
            return true;
        }
    });

    $options = fn (string $driver) => new RetrievalOptions(minScore: 0.0, hybridDriver: 'tsvector', rerankDriver: $driver, mmr: false);

    $reranked = app(Retriever::class)->retrieve('beccaio', $options('prefers-sea'));
    $fallback = app(Retriever::class)->retrieve('beccaio', $options('broken'));
    $flat = app(Retriever::class)->retrieve('beccaio', $options('flat'));

    expect(titles($reranked)[0])->toBe('Cronaca del porto')
        ->and($reranked->chunks->first()->score)->toBe(0.9)
        ->and(titles($fallback)[0])->toBe('Il conto di Giovanni')
        ->and(titles($flat)[0])->toBe('Il conto di Giovanni')
        ->and($flat->chunks->first()->score)->not->toBe(0.0);
});

it('lets the reranker see a rare name only the keyword leg found', function (): void {
    // Fake embeddings rank chunks arbitrarily: a hundred fillers fill the
    // vector list ahead of the one chunk that names the church.
    foreach (range(1, 100) as $i) {
        TestBook::create(['title' => "Riempitivo {$i}"])->pages()->create([
            'number' => 1,
            'content' => "Pagina {$i} di una cronaca qualunque, con fatti del paese e del suo porto.",
        ]);
    }

    TestBook::create(['title' => 'Le urne romane'])->pages()->create([
        'number' => 34,
        'content' => 'La solitaria chiesetta di Santa Maria del Bando sul cielo di Atrani.',
    ]);

    FilamentAi::ingestSync('books');
    FullText::refreshStatistics(DB::connection());

    app(RerankerManager::class)->register('knows-the-name', fn () => new class implements Reranker
    {
        public function score(string $question, array $passages): array
        {
            return array_map(static fn (string $p): float => str_contains($p, 'Bando') ? 0.9 : 0.1, $passages);
        }

        public function isAvailable(): bool
        {
            return true;
        }
    });

    $search = fn () => titles(app(Retriever::class)->retrieve('Santa Maria del Bando', new RetrievalOptions(
        topK: 5, fetchK: 20, minScore: 0.0, hybridDriver: 'tsvector', rerankDriver: 'knows-the-name', mmr: false,
    )));

    config(['filament-ai.retrieval.rerank.candidates' => 10]);

    // The old default: the keyword hit fused below the reranker's window.
    config(['filament-ai.retrieval.hybrid.weight' => 0.4]);
    $before = $search();

    config(['filament-ai.retrieval.hybrid.weight' => (require __DIR__.'/../../config/filament-ai.php')['retrieval']['hybrid']['weight']]);
    $after = $search();

    expect($before)->not->toContain('Le urne romane')
        ->and($after[0])->toBe('Le urne romane');
});
