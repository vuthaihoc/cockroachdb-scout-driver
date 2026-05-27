<?php

declare(strict_types=1);

namespace Hocvt\CrdbScout\Engines;

use Hocvt\CrdbScout\Attributes\SearchUsingExact;
use Hocvt\CrdbScout\Attributes\SearchUsingFuzzy;
use Hocvt\CrdbScout\Attributes\SearchUsingTrigram;
use Illuminate\Support\Arr;
use Laravel\Scout\Attributes\SearchUsingFullText;
use Laravel\Scout\Builder;
use Laravel\Scout\Engines\DatabaseEngine;
use ReflectionMethod;

/**
 * CockroachDB Scout Engine.
 *
 * Extends Laravel Scout's DatabaseEngine to support CockroachDB-specific
 * index strategies via PHP Attributes on the model's toSearchableArray().
 *
 * Search strategy priority (per column):
 *  1. SearchUsingFullText  → @@ plainto_tsquery()  (Full-text Inverted Index)
 *  2. SearchUsingFuzzy     → word_similarity() >= N (GIN Trigram, typo-tolerant)
 *  3. SearchUsingTrigram   → ILIKE '%keyword%'      (GIN Trigram, substring)
 *  4. SearchUsingPrefix    → ILIKE 'keyword%'       (B-Tree prefix)
 *  5. SearchUsingExact     → col = ?                (B-Tree / GIN exact)
 *  6. Default              → col = ?                (fallback to exact)
 */
class CrdbEngine extends DatabaseEngine
{
    /**
     * The reserved key used to store field scoping in the Scout builder's wheres array.
     * This key is consumed by the engine and must never reach the actual SQL query.
     */
    public const SEARCH_IN_FIELDS_KEY = '__crdb_search_in_fields';

    /**
     * Build the initial text search database query for all relevant columns.
     * This overrides the parent to add CockroachDB-specific search strategies.
     *
     * @param  array<int, string>  $columns
     * @param  array<int, string>  $prefixColumns
     * @param  array<int, string>  $fullTextColumns
     * @return \Illuminate\Database\Eloquent\Builder
     */
    protected function initializeSearchQuery(
        Builder $builder,
        array $columns,
        array $prefixColumns = [],
        array $fullTextColumns = [],
    ) {
        $query = method_exists($builder->model, 'newScoutQuery')
            ? $builder->model->newScoutQuery($builder)
            : $builder->model->newQuery();

        if (blank($builder->query)) {
            return $query;
        }

        // Apply field scoping from the searchInFields() macro.
        $scopedFields = $builder->wheres[self::SEARCH_IN_FIELDS_KEY] ?? null;
        if ($scopedFields !== null) {
            $columns = array_values(array_intersect($columns, $scopedFields));
            $fullTextColumns = array_values(array_intersect($fullTextColumns, $scopedFields));
            $prefixColumns = array_values(array_intersect($prefixColumns, $scopedFields));
        }

        // Resolve per-column search strategies from PHP Attributes.
        $trigramColumns = $this->getTrigramColumns($builder);
        $exactColumns = $this->getExactColumns($builder);
        $fuzzyData = $this->getFuzzyData($builder);

        return $query->where(function ($query) use (
            $builder,
            $columns,
            $prefixColumns,
            $fullTextColumns,
            $trigramColumns,
            $fuzzyData,
        ) {
            // Allow searching by primary key if the query is a numeric string.
            $canSearchPrimaryKey = ctype_digit($builder->query) &&
                in_array($builder->model->getKeyType(), ['int', 'integer']) &&
                $builder->query <= PHP_INT_MAX &&
                in_array($builder->model->getScoutKeyName(), $columns);

            if ($canSearchPrimaryKey) {
                $query->orWhere($builder->model->getQualifiedKeyName(), $builder->query);
            }

            foreach ($columns as $column) {
                // Skip primary key if already handled above.
                if ($canSearchPrimaryKey && $column === $builder->model->getScoutKeyName()) {
                    continue;
                }

                $qualifiedColumn = $builder->model->qualifyColumn($column);

                // 1. Full-text columns are handled separately below.
                if (in_array($column, $fullTextColumns)) {
                    continue;
                }

                // 2. Fuzzy search: word_similarity() >= threshold (GIN Trigram).
                if (array_key_exists($column, $fuzzyData)) {
                    $query->orWhereRaw(
                        "word_similarity(?, {$qualifiedColumn}) >= ?",
                        [$builder->query, $fuzzyData[$column]],
                    );

                    continue;
                }

                // 3. Trigram: ILIKE '%keyword%' (GIN Trigram substring match).
                if (in_array($column, $trigramColumns)) {
                    $query->orWhere($qualifiedColumn, 'ilike', '%'.$builder->query.'%');

                    continue;
                }

                // 4. Prefix: ILIKE 'keyword%' (B-Tree prefix match).
                if (in_array($column, $prefixColumns)) {
                    $query->orWhere($qualifiedColumn, 'ilike', $builder->query.'%');

                    continue;
                }

                // 5. Exact match (= operator) for explicitly marked or default columns.
                // CockroachDB performs well with exact match on B-Tree / GIN indexes.
                $query->orWhere($qualifiedColumn, '=', $builder->query);
            }

            // Full-text search: @@ plainto_tsquery() / phraseto_tsquery() / websearch_to_tsquery().
            if (count($fullTextColumns) > 0) {
                $query->orWhereFullText(
                    array_map(
                        fn ($col) => $builder->model->qualifyColumn($col),
                        $fullTextColumns,
                    ),
                    $builder->query,
                    $this->getFullTextOptions($builder),
                );
            }
        });
    }

    /**
     * Add additional developer-defined constraints to the query.
     * We filter out our reserved internal key so it never reaches the SQL layer.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    protected function addAdditionalConstraints(Builder $builder, $query)
    {
        return $query
            ->when(! is_null($builder->callback), function ($query) use ($builder) {
                call_user_func($builder->callback, $query, $builder, $builder->query);
            })
            ->when(! $builder->callback && count($builder->wheres) > 0, function ($query) use ($builder) {
                foreach ($builder->wheres as $key => $value) {
                    // Skip internal Scout keys and our own scoping key.
                    if (in_array($key, ['__soft_deleted', self::SEARCH_IN_FIELDS_KEY])) {
                        continue;
                    }
                    $query->where($key, '=', $value);
                }
            })
            ->when(! $builder->callback && count($builder->whereIns) > 0, function ($query) use ($builder) {
                foreach ($builder->whereIns as $key => $values) {
                    $query->whereIn($key, $values);
                }
            })
            ->when(! $builder->callback && count($builder->whereNotIns) > 0, function ($query) use ($builder) {
                foreach ($builder->whereNotIns as $key => $values) {
                    $query->whereNotIn($key, $values);
                }
            })
            ->when(! is_null($builder->queryCallback), function ($query) use ($builder) {
                call_user_func($builder->queryCallback, $query);
            });
    }

    /**
     * Determine if results should be ordered by relevance score.
     * Activates when Full-text or Fuzzy columns are present and no explicit ordering exists.
     */
    protected function shouldOrderByRelevance(Builder $builder): bool
    {
        $hasFullText = count($this->getFullTextColumns($builder)) > 0;
        $hasFuzzy = count($this->getFuzzyData($builder)) > 0;

        return ($hasFullText || $hasFuzzy) && empty($builder->orders);
    }

    /**
     * Add ORDER BY relevance combining ts_rank() (full-text) and word_similarity() (fuzzy).
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    protected function orderByRelevance(Builder $builder, $query)
    {
        $expressions = [];
        $bindings = [];

        $fullTextColumns = $this->getFullTextColumns($builder);
        $fuzzyData = $this->getFuzzyData($builder);

        // Relevance score from full-text: ts_rank(to_tsvector(), tsquery).
        if (count($fullTextColumns) > 0) {
            $options = $this->getFullTextOptions($builder);
            $language = $options['language'] ?? 'english';
            $tsFunction = match ($options['mode'] ?? 'plain') {
                'phrase' => 'phraseto_tsquery',
                'websearch' => 'websearch_to_tsquery',
                default => 'plainto_tsquery',
            };

            $vectors = collect($fullTextColumns)
                ->map(fn ($col) => sprintf("to_tsvector('%s', %s)", $language, $builder->model->qualifyColumn($col)))
                ->implode(' || ');

            $expressions[] = "ts_rank({$vectors}, {$tsFunction}(?))";
            $bindings[] = $builder->query;
        }

        // Relevance score from fuzzy: word_similarity(keyword, column).
        foreach ($fuzzyData as $column => $threshold) {
            $expressions[] = sprintf('word_similarity(?, %s)', $builder->model->qualifyColumn($column));
            $bindings[] = $builder->query;
        }

        if (count($expressions) > 0) {
            $combined = implode(' + ', $expressions);
            $query->orderByRaw("({$combined}) DESC", $bindings);
        }

        return $query;
    }

    // -------------------------------------------------------------------------
    // Helpers: Attribute column resolution
    // -------------------------------------------------------------------------

    /**
     * Get columns marked with #[SearchUsingTrigram].
     *
     * @return array<int, string>
     */
    protected function getTrigramColumns(Builder $builder): array
    {
        return $this->resolveAttributeColumns($builder, SearchUsingTrigram::class);
    }

    /**
     * Get columns marked with #[SearchUsingExact].
     *
     * @return array<int, string>
     */
    protected function getExactColumns(Builder $builder): array
    {
        return $this->resolveAttributeColumns($builder, SearchUsingExact::class);
    }

    /**
     * Get columns and their thresholds from #[SearchUsingFuzzy].
     *
     * @return array<string, float> e.g. ['title' => 0.4, 'name' => 0.3]
     */
    protected function getFuzzyData(Builder $builder): array
    {
        $result = [];

        foreach ((new ReflectionMethod($builder->model, 'toSearchableArray'))
            ->getAttributes(SearchUsingFuzzy::class) as $attribute) {
            $args = $attribute->getArguments();
            $columns = Arr::wrap($args[0]);
            $threshold = (float) ($args[1] ?? config('scout-crdb.default_fuzzy_threshold', 0.3));

            foreach ($columns as $column) {
                $result[$column] = $threshold;
            }
        }

        return $result;
    }

    /**
     * Get columns for a given attribute class by reading reflection on toSearchableArray().
     *
     * @param  class-string  $attributeClass
     * @return array<int, string>
     */
    protected function resolveAttributeColumns(Builder $builder, string $attributeClass): array
    {
        $columns = [];

        foreach ((new ReflectionMethod($builder->model, 'toSearchableArray'))
            ->getAttributes($attributeClass) as $attribute) {
            $columns = array_merge($columns, Arr::wrap($attribute->getArguments()[0]));
        }

        return $columns;
    }
}
