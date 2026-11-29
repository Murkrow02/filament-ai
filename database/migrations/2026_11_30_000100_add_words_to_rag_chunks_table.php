<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Murkrow\FilamentAi\Support\FullText;
use Murkrow\FilamentAi\Support\Tables;

/**
 * The whole-word tsvector next to the stemmed one (see FullText): a stemming
 * language folds proper nouns into common words ("Bando" into "banda"), and
 * the lexical leg needs the words as written to keep a rare name rare.
 *
 * Adds the column, its index and its statistics table, and points the trigger
 * at both columns. A small corpus is filled here; a large one by
 * `php artisan ai:fulltext`, and until that has run and counted the words the
 * lexical leg keeps searching the stemmed column alone.
 */
return new class extends Migration
{
    private const INLINE_BACKFILL_LIMIT = 20000;

    public function getConnection(): ?string
    {
        return Tables::connection();
    }

    public function up(): void
    {
        /** @var Connection $connection */
        $connection = DB::connection(Tables::connection());

        if ($connection->getDriverName() !== 'pgsql' || ! FullText::installed($connection)) {
            return;
        }

        FullText::install($connection);

        if (FullText::hasWords($connection) && $connection->table(Tables::chunks())->count() <= self::INLINE_BACKFILL_LIMIT) {
            FullText::backfill($connection);
            FullText::refreshStatistics($connection);
        }
    }

    public function down(): void
    {
        /** @var Connection $connection */
        $connection = DB::connection(Tables::connection());

        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        $chunks = Tables::chunks();

        $connection->statement('DROP TABLE IF EXISTS '.Tables::words());
        $connection->statement("DROP INDEX IF EXISTS {$chunks}_".FullText::WORDS_COLUMN.'_gin');
        $connection->statement("ALTER TABLE {$chunks} DROP COLUMN IF EXISTS ".FullText::WORDS_COLUMN);
        FullText::forget();

        if (FullText::installed($connection)) {
            // Back to a trigger that fills the stemmed column alone.
            $connection->statement(
                'CREATE OR REPLACE FUNCTION '.FullText::TRIGGER_FUNCTION.'() RETURNS trigger LANGUAGE plpgsql AS $fn$ '
                .'BEGIN NEW.'.FullText::COLUMN.' := '.FullText::expression('NEW.content', FullText::language()).'; RETURN NEW; END $fn$'
            );
        }
    }
};
