<?php

declare(strict_types=1);

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Tools\Request;
use Murkrow\FilamentAi\Agent\Tools\SearchKnowledge;
use Murkrow\FilamentAi\Contracts\LanguageModel;
use Murkrow\FilamentAi\Contracts\Retriever;
use Murkrow\FilamentAi\Data\RetrievalOptions;
use Murkrow\FilamentAi\Facades\FilamentAi;
use Murkrow\FilamentAi\Llm\FakeLanguageModel;
use Murkrow\FilamentAi\Tests\Fixtures\TestBook;

/**
 * A library, with query expansion and the model reranker both switched on,
 * and a language model that records every call made to it.
 */
function modelFreeLibrary(): FakeLanguageModel
{
    $book = TestBook::create(['title' => 'Cronaca cittadina']);
    $book->pages()->create(['number' => 7, 'content' => 'Il podesta Guido Novello convoco il consiglio generale nel mese di marzo. La delibera venne approvata a maggioranza.']);
    $book->pages()->create(['number' => 8, 'content' => 'Le mura vennero rinforzate con nuove torri di guardia. I lavori durarono due stagioni intere.']);
    $book->pages()->create(['number' => 9, 'content' => 'Il beccaio Nicola vendeva la trippa al mercato vecchio ogni sabato mattina.']);

    FilamentAi::ingestSync('books');

    config()->set('filament-ai.retrieval.expansion.enabled', true);
    config()->set('filament-ai.retrieval.rerank.driver', 'llm');

    $llm = new FakeLanguageModel;
    app()->instance(LanguageModel::class, $llm);

    return $llm;
}

it('calls the language model for a search when nothing says otherwise', function (): void {
    $llm = modelFreeLibrary();

    (new SearchKnowledge(['books']))->handle(new Request(['query' => 'chi convoco il consiglio']));

    // The guard of every test below: here the model IS called, so an empty
    // list there means the search skipped it, not that the fake is deaf.
    expect($llm->received())->not->toBeEmpty();
});

it('calls no language model when the agent tools are model-free', function (): void {
    $llm = modelFreeLibrary();
    config()->set('filament-ai.agent.knowledge.model_free', true);

    $tool = new SearchKnowledge(['books']);

    $plain = $tool->handle(new Request(['query' => 'chi convoco il consiglio']));
    $rewritten = $tool->handle(new Request([
        'query' => 'cosa vendeva il macellaio',
        'rewrites' => ['il beccaio vendeva la trippa al mercato', 'beccaio macellaio trippa carne mercato'],
    ]));
    $exact = $tool->handle(new Request(['query' => 'Guido Novello', 'exact' => true, 'rewrites' => ['podesta']]));

    expect($llm->received())->toBe([])
        ->and($plain)->toContain('[#1]')->toContain('Cronaca cittadina')
        ->and($rewritten)->toContain('beccaio')
        ->and($exact)->toContain('Guido Novello');
});

it('offers the rewrites argument only to a model-free caller', function (): void {
    $schema = new JsonSchemaTypeFactory;

    expect((new SearchKnowledge(['books']))->schema($schema))->not->toHaveKey('rewrites')
        ->and((new SearchKnowledge(['books']))->description())->not->toContain('calls no language model');

    config()->set('filament-ai.agent.knowledge.model_free', true);

    expect((new SearchKnowledge(['books']))->schema($schema))->toHaveKey('rewrites')
        ->and((new SearchKnowledge(['books']))->description())->toContain('calls no language model');
});

it('searches the caller\'s rewrites in place of the model\'s', function (): void {
    $llm = modelFreeLibrary();
    config()->set('filament-ai.retrieval.rerank.driver', null);

    $retriever = app(Retriever::class);

    // An empty list is still the caller's answer: no rewrites, and none asked for.
    $retriever->retrieve('chi convoco il consiglio', new RetrievalOptions(rewrites: []));
    $result = $retriever->retrieve('cosa vendeva il macellaio', new RetrievalOptions(
        rewrites: ['  il beccaio vendeva la trippa al mercato  ', '', 'cosa vendeva il macellaio', str_repeat('x', 601)],
    ));

    expect($llm->received())->toBe([])
        ->and($result->chunks)->not->toBeEmpty();
});
