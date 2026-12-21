<?php

declare(strict_types=1);

namespace Murkrow\FilamentAi\Agent\Resources;

use Illuminate\Database\Eloquent\Builder;

/**
 * The query every agent read and write of a resource starts from.
 *
 * The rows the resource's table lists: the table's own `->query()` (and
 * `modifyQueryUsing()`) when its `table()` sets one -- several resources over
 * one model, each table showing its own kind of row -- else
 * `Resource::getEloquentQuery()`, tenant scoping and whatever the host
 * narrowed there. Then the resource's optional
 *
 *     public static function agentQuery(Builder $query): Builder
 *
 * for what the panel's people may see but the agent must not: soft-deleted
 * rows a table shows on purpose, records kept out of a language model's
 * context. Not part of the `AgentResource` interface, so resources written
 * before it keep working.
 */
final class AgentQuery
{
    /**
     * @param  class-string<\Filament\Resources\Resource>  $resource
     */
    public static function for(string $resource): Builder
    {
        $query = app(ResourceInspector::class)->tableQuery($resource) ?? $resource::getEloquentQuery();

        return method_exists($resource, 'agentQuery') ? $resource::agentQuery($query) : $query;
    }
}
