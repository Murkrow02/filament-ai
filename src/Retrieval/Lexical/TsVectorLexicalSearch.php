<?php

declare(strict_types=1);

namespace Murkrow\FilamentAi\Retrieval\Lexical;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Murkrow\FilamentAi\Contracts\LexicalSearch;
use Murkrow\FilamentAi\Data\VectorQuery;
use Murkrow\FilamentAi\Support\FullText;
use Murkrow\FilamentAi\Support\Tables;

/**
 * Postgres full-text search over the chunk table.
 *
 * Complements the vector leg on the cases embeddings are weakest at: exact
 * names, dates, catalogue numbers and rare proper nouns, where lexical match is
 * precisely what the user meant.
 *
 * Every query word is its own OR'ed term, weighted by how rare it is (the IDF
 * half of BM25): a chunk with "beccaio" and "trippa" outranks one with
 * "Giovanni" and "casa", and a chunk missing one word of the question is still
 * found. `websearch_to_tsquery` would AND the words, and `ts_rank` has no
 * notion of rarity, which together lose most of what a lexical leg is for.
 *
 * A word scores in full when the chunk has it as written (the whole-word
 * column, see FullText) and at half weight when only its stem matches: "Santa
 * Maria del Bando" must find the two chunks with "Bando" before the five
 * thousand with "banda". Each pair of adjacent query words found adjacent in
 * the chunk adds again, so a name scores above its scattered words. Common
 * words never widen the search, but they still score on the chunks the rare
 * ones found.
 *
 * Reads the indexed `content_tsv` column and is unavailable until its migration
 * has run: computing tsvectors on the fly means one sequential scan of every
 * chunk per query word, which on a real corpus stalls the database.
 */
final class TsVectorLexicalSearch implements LexicalSearch
{
    /** Longer questions are cut: past this, extra words only add noise and cost. */
    private const MAX_TERMS = 32;

    /** Words in more than this share of chunks never select candidates: every candidate is read and scored, so a common word costs seconds. They still score. */
    private const MAX_FILTER_FREQUENCY = 0.01;

    /** Only the rarest words select candidates; the others score the ones those found. */
    private const MAX_SELECTING_TERMS = 4;

    /** A question made only of words this common is left to the vector leg. */
    private const MAX_DOCUMENT_FREQUENCY = 0.08;

    /** Only the rarest words of a question are scored. */
    private const MAX_SCORED_TERMS = 10;

    /** Only the heaviest pairs of adjacent words are scored. */
    private const MAX_SCORED_PAIRS = 6;

    /** A word whose stem matches but not as written. */
    private const STEM_WEIGHT = 0.5;

    /** Two query words found next to each other, on top of the words' own score. */
    private const PAIR_WEIGHT = 0.5;

    public function isAvailable(): bool
    {
        $connection = $this->connection();

        return $connection->getDriverName() === 'pgsql' && FullText::installed($connection);
    }

    /**
     * @return array<int, int>
     */
    public function candidates(string $query, VectorQuery $filters, int $limit): array
    {
        $terms = self::sequence($query);

        if ($terms === [] || ! $this->isAvailable()) {
            return [];
        }

        $timeout = (int) config('filament-ai.retrieval.hybrid.timeout_ms', 3000);

        // A slow keyword search must never hold up an answer or the database:
        // past the timeout the vector leg answers alone.
        try {
            return $this->connection()->transaction(function () use ($terms, $filters, $limit, $timeout): array {
                if ($timeout <= 0) {
                    return $this->search($terms, $filters, $limit);
                }

                // SET LOCAL outlives a savepoint: when the caller already had a
                // transaction open, put its own timeout back afterwards. On a
                // timeout the rollback undoes the SET LOCAL by itself, and the
                // aborted transaction would refuse the reset anyway.
                $previous = (string) $this->connection()->selectOne('SHOW statement_timeout')->statement_timeout;
                $this->connection()->statement("SET LOCAL statement_timeout = {$timeout}");

                $ids = $this->search($terms, $filters, $limit);
                $this->connection()->statement('SELECT set_config(?, ?, true)', ['statement_timeout', $previous]);

                return $ids;
            });
        } catch (QueryException $exception) {
            report($exception);

            return [];
        }
    }

    /**
     * @param  list<string>  $terms
     * @return array<int, int>
     */
    private function search(array $terms, VectorQuery $filters, int $limit): array
    {
        $connection = $this->connection();
        $chunks = Tables::chunks();
        $documents = Tables::documents();
        $stemmed = 'c.'.FullText::COLUMN;
        $whole = 'c.'.FullText::WORDS_COLUMN;
        $useWords = FullText::wordsReady($connection);

        // Every tsquery goes into the statements below as a constant: a query
        // computed inside the statement (a CTE, a join) cannot use the GIN
        // index, and each term then costs a scan of the whole table.
        $words = $this->tsqueries($terms);

        $total = $this->corpusSize();
        $large = $total >= 1000;
        $filterCap = $large ? (int) ceil($total * self::MAX_FILTER_FREQUENCY) : null;
        $commonCap = $large ? (int) ceil($total * self::MAX_DOCUMENT_FREQUENCY) : null;
        $idf = static fn (int $df): float => log(1 + ($total - $df + 0.5) / ($df + 0.5));

        $stemDf = $this->frequencies(array_values(array_filter(array_column($words, 'stem'))), Tables::lexemes(), FullText::COLUMN, $commonCap);
        $wholeDf = $useWords
            ? $this->frequencies(array_values(array_filter(array_map(static fn (array $w): ?string => $w['stem'] === null ? null : $w['whole'], $words))), Tables::words(), FullText::WORDS_COLUMN, $commonCap)
            : [];

        // One entry per content word: its full weight, the condition that
        // earns it, and whether it is rare enough to select candidates.
        $scored = [];

        foreach ($words as $word) {
            if ($word['stem'] === null) {
                continue; // a stop word: it only counts inside a pair
            }

            $sdf = $stemDf[$word['stem']] ?? 0;
            $wdf = $useWords && $word['whole'] !== null ? ($wholeDf[$word['whole']] ?? 0) : 0;

            if ($sdf <= 0 && $wdf <= 0) {
                continue;
            }

            $key = $word['stem'].'|'.$word['whole'];

            if (isset($scored[$key])) {
                continue;
            }

            $scored[$key] = [
                'stem' => $sdf > 0 ? $word['stem'] : null,
                'stem_idf' => $sdf > 0 ? $idf($sdf) * ($wdf > 0 ? self::STEM_WEIGHT : 1.0) : 0.0,
                'whole' => $wdf > 0 ? $word['whole'] : null,
                'whole_idf' => $wdf > 0 ? $idf($wdf) : 0.0,
                'stem_df' => $sdf,
                'whole_df' => $wdf,
            ];
        }

        // The rarest words carry the match; a long question's other words
        // would only make the scoring wider.
        uasort($scored, static fn (array $a, array $b): int => max($b['whole_idf'], $b['stem_idf']) <=> max($a['whole_idf'], $a['stem_idf']));
        $scored = array_slice($scored, 0, self::MAX_SCORED_TERMS, true);

        // Candidates: the rarest few words, as written when the corpus has
        // them so, by their stem otherwise. Every candidate is read and scored
        // against every word, so each selector must stay narrow: on 250k chunks
        // ten words in both forms meant tens of thousands of rows and seconds.
        $selectors = [];

        foreach ($scored as $term) {
            if (count($selectors) >= self::MAX_SELECTING_TERMS) {
                break;
            }

            [$column, $q, $df] = $term['whole'] !== null
                ? [$whole, $term['whole'], $term['whole_df']]
                : [$stemmed, $term['stem'], $term['stem_df']];

            if ($filterCap === null || $df <= $filterCap) {
                $selectors[] = [$column, $q];
            }
        }

        if ($selectors === []) {
            // Only common words: the rarest few together, or nothing when it
            // is a single common word the vector leg handles better.
            $rarest = array_values(array_slice($scored, 0, 3, true));

            if ($rarest === [] || in_array(null, array_column($rarest, 'stem'), true)
                || (count($rarest) === 1 && $commonCap !== null && $rarest[0]['stem_df'] > $commonCap)) {
                return [];
            }

            $where = [["{$stemmed} @@ ?::tsquery", [implode(' & ', array_map(static fn (array $t): string => "({$t['stem']})", $rarest))]]];
        } else {
            $byColumn = [];

            foreach ($selectors as [$column, $q]) {
                $byColumn[$column][] = "({$q})";
            }

            $where = [];

            foreach ($byColumn as $column => $parts) {
                $where[] = ["{$column} @@ ?::tsquery", [implode(' | ', array_unique($parts))]];
            }
        }

        // Scored on the copies the inner query below makes, not on the table.
        $scores = [];
        $scoreBindings = [];

        foreach ($scored as $term) {
            $cases = [];

            if ($term['whole'] !== null) {
                $cases[] = 'WHEN s.words @@ ?::tsquery THEN ?::float8';
                array_push($scoreBindings, $term['whole'], $term['whole_idf']);
            }

            if ($term['stem'] !== null) {
                $cases[] = 'WHEN s.stems @@ ?::tsquery THEN ?::float8';
                array_push($scoreBindings, $term['stem'], $term['stem_idf']);
            }

            $scores[] = 'CASE '.implode(' ', $cases).' ELSE 0 END';
        }

        if ($useWords) {
            foreach ($this->pairs($words, $scored) as [$q, $weight]) {
                $scores[] = 'CASE WHEN s.words @@ ?::tsquery THEN ?::float8 ELSE 0 END';
                array_push($scoreBindings, $q, $weight);
            }
        }

        [$filterSql, $filterBindings] = $this->filters($filters);

        $whereSql = implode(' OR ', array_column($where, 0));
        $whereBindings = array_merge(...array_column($where, 1));

        // The tsvectors are stored compressed, out of line, and every `@@` on
        // the column fetches and unpacks them again: twenty tests a chunk made
        // the scoring nearly the whole cost of the search. Appending an empty
        // tsvector leaves an unpacked copy, made once per chunk, and OFFSET 0
        // keeps the planner from folding the inner query back into the outer.
        $copies = "{$stemmed} || ''::tsvector AS stems".($useWords ? ", {$whole} || ''::tsvector AS words" : '');

        $rows = $connection->select(
            'SELECT s.id, ('.implode(' + ', $scores).") AS score
            FROM (
                SELECT c.id, {$copies}
                FROM {$chunks} c
                JOIN {$documents} d ON d.id = c.document_id
                WHERE ({$whereSql}) AND c.embedded_at IS NOT NULL{$filterSql}
                OFFSET 0
            ) s
            ORDER BY score DESC, s.id
            LIMIT ?",
            [...$scoreBindings, ...$whereBindings, ...$filterBindings, $limit],
        );

        return array_map(static fn (object $row): int => (int) $row->id, $rows);
    }

    /**
     * Adjacent words of the question as whole-word phrases ("del" <-> "bando"),
     * the heaviest first: a pair is worth the rarity of its content words, so
     * one made of a stop word and a name still counts.
     *
     * @param  list<array{whole: ?string, stem: ?string}>  $words
     * @param  array<string, array<string, mixed>>  $scored
     * @return list<array{0: string, 1: float}>
     */
    private function pairs(array $words, array $scored): array
    {
        $kept = [];

        foreach ($scored as $term) {
            if ($term['whole'] !== null) {
                $kept[$term['whole']] = $term['whole_idf'];
            }
        }

        $pairs = [];

        for ($i = 0; $i + 1 < count($words); $i++) {
            [$a, $b] = [$words[$i], $words[$i + 1]];

            if ($a['whole'] === null || $b['whole'] === null || $a['whole'] === $b['whole']) {
                continue;
            }

            // A stop word is the glue of a name ("del", "di"); it adds nothing itself.
            $weight = ($a['stem'] !== null ? ($kept[$a['whole']] ?? 0.0) : 0.0)
                + ($b['stem'] !== null ? ($kept[$b['whole']] ?? 0.0) : 0.0);

            if ($weight <= 0) {
                continue;
            }

            $pairs["{$a['whole']} <-> {$b['whole']}"] = $weight * self::PAIR_WEIGHT;
        }

        arsort($pairs);

        $out = [];

        foreach (array_slice($pairs, 0, self::MAX_SCORED_PAIRS, true) as $q => $weight) {
            $out[] = [(string) $q, $weight];
        }

        return $out;
    }

    /**
     * How many chunks each query occurs in: from a statistics table that
     * `ai:fulltext` fills, and counted live for words it does not know yet
     * (all of them before the first refresh), stopping at `$cap`.
     *
     * @param  list<string>  $queries
     * @return array<string, int>
     */
    private function frequencies(array $queries, string $table, string $column, ?int $cap): array
    {
        $connection = $this->connection();
        $queries = array_values(array_unique($queries));
        $known = [];
        $words = [];

        foreach ($queries as $q) {
            // A single lexeme, as plainto_tsquery prints it: 'word'.
            if (preg_match("/^'((?:[^']|'')+)'$/u", $q, $match) === 1) {
                $words[str_replace("''", "'", $match[1])] = $q;
            }
        }

        if ($words !== [] && $this->hasStatistics($table)) {
            $rows = $connection->table($table)->whereIn('word', array_map(strval(...), array_keys($words)))->get(['word', 'ndoc']);

            foreach ($rows as $row) {
                $known[$words[$row->word]] = (int) $row->ndoc;
            }
        }

        $frequencies = [];

        foreach ($queries as $q) {
            if (isset($known[$q])) {
                $frequencies[$q] = $known[$q];

                continue;
            }

            $count = 'SELECT 1 FROM '.Tables::chunks()." c WHERE c.{$column} @@ ?::tsquery";

            $frequencies[$q] = (int) $connection->selectOne(
                'SELECT count(*) AS n FROM ('.$count.($cap === null ? '' : ' LIMIT '.($cap + 1)).') s',
                [$q],
            )->n;
        }

        return $frequencies;
    }

    private function hasStatistics(string $table): bool
    {
        $connection = $this->connection();

        return $connection->selectOne('SELECT to_regclass(?) AS t', [$table])->t !== null
            && $connection->table($table)->exists();
    }

    /**
     * The planner's row estimate is free and close enough for a logarithm;
     * a never-analysed table (-1, or 0) is counted instead.
     */
    private function corpusSize(): float
    {
        $estimate = (float) ($this->connection()->selectOne(
            'SELECT reltuples AS n FROM pg_class WHERE oid = to_regclass(?)',
            [Tables::chunks()],
        )->n ?? 0);

        return max(1.0, $estimate > 0 ? $estimate : (float) $this->connection()->table(Tables::chunks())->count());
    }

    /**
     * Each word, in question order, as the stemmed tsquery of the configured
     * language (null for a stop word) and as a whole word.
     *
     * @param  list<string>  $terms
     * @return list<array{whole: ?string, stem: ?string}>
     */
    private function tsqueries(array $terms): array
    {
        $language = FullText::language();
        $simple = FullText::WORDS_LANGUAGE;
        $placeholders = implode(', ', array_fill(0, count($terms), '(?, ?::int)'));
        $bindings = [];

        foreach ($terms as $i => $term) {
            array_push($bindings, $term, $i);
        }

        $rows = $this->connection()->select(
            "SELECT plainto_tsquery('{$language}'::regconfig, ".FullText::FUNCTION."(w))::text AS stem,
                    plainto_tsquery('{$simple}'::regconfig, ".FullText::FUNCTION."(w))::text AS whole
             FROM (VALUES {$placeholders}) AS t(w, i) ORDER BY i",
            $bindings,
        );

        return array_map(static fn (object $row): array => [
            'stem' => (string) $row->stem === '' ? null : (string) $row->stem,
            'whole' => (string) $row->whole === '' ? null : (string) $row->whole,
        ], $rows);
    }

    /**
     * The words of a query, lower-cased and de-duplicated. Stop words are left
     * in: `plainto_tsquery` drops them for the configured language.
     *
     * @return list<string>
     */
    public static function terms(string $query): array
    {
        return array_values(array_unique(self::sequence($query)));
    }

    /**
     * The words of a query in order, repeats included, so adjacent words
     * stay adjacent.
     *
     * @return list<string>
     */
    private static function sequence(string $query): array
    {
        preg_match_all('/[\p{L}\p{N}]+(?:[\'\x{2019}][\p{L}]+)?/u', mb_strtolower($query), $matches);

        $words = [];

        foreach ($matches[0] as $word) {
            // Elided articles ("dell'ingenuo") carry the word after the apostrophe.
            $word = (string) preg_replace('/^\p{L}{1,4}[\'\x{2019}]/u', '', $word);

            if (mb_strlen($word) < 2) {
                continue;
            }

            $words[] = $word;
        }

        return array_slice($words, 0, self::MAX_TERMS);
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function filters(VectorQuery $filters): array
    {
        $sql = '';
        $bindings = [];

        $in = static function (string $column, array $values) use (&$sql, &$bindings): void {
            // An empty list closes the door, as in the vector store.
            if ($values === []) {
                $sql .= ' AND 0 = 1';

                return;
            }

            $sql .= " AND {$column} IN (".implode(', ', array_fill(0, count($values), '?')).')';
            array_push($bindings, ...array_values($values));
        };

        if ($filters->sourceKeys !== null) {
            $in('c.source_key', $filters->sourceKeys);
        }

        if ($filters->documentIds !== null) {
            $in('c.document_id', $filters->documentIds);
        }

        if ($filters->externalIds !== null) {
            $in('d.external_id', array_map(strval(...), $filters->externalIds));
        }

        if ($filters->positionFrom !== null) {
            $sql .= ' AND c.position_end >= ?';
            $bindings[] = $filters->positionFrom;
        }

        if ($filters->positionTo !== null) {
            $sql .= ' AND c.position_start <= ?';
            $bindings[] = $filters->positionTo;
        }

        return [$sql, $bindings];
    }

    private function connection(): Connection
    {
        /** @var Connection */
        return DB::connection(Tables::connection());
    }
}
