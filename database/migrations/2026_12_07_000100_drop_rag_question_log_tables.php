<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Murkrow\FilamentAi\Support\Tables;

/**
 * The single-question answerer left the package in 7.0.0 (FilamentAi::ask(),
 * ai:ask, the MCP answer_question tool, the playground's answer mode and the
 * Questions log): the assistant is the way to ask. Its tables go with it --
 * citations first (they reference questions), then questions (they
 * reference conversations), then the conversations.
 *
 * Not reversible on purpose: the code that read and wrote them is gone.
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return Tables::connection();
    }

    public function up(): void
    {
        Schema::dropIfExists(Tables::citations());
        Schema::dropIfExists(Tables::queries());
        Schema::dropIfExists(Tables::conversations());
    }

    public function down(): void
    {
        //
    }
};
