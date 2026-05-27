<?php

declare(strict_types=1);

namespace Hocvt\CrdbScout\Attributes;

use Attribute;

/**
 * Mark columns to be searched using word_similarity() for fuzzy (typo-tolerant) matching.
 * Requires a GIN trigram index and the pg_trgm extension.
 *
 * Example migration:
 *   CREATE EXTENSION IF NOT EXISTS pg_trgm;
 *   CREATE INDEX ON products USING GIN (title gin_trgm_ops);
 *
 * Usage:
 *   #[SearchUsingFuzzy(['title'], threshold: 0.4)]
 *   public function toSearchableArray(): array { ... }
 *
 * @param  float  $threshold  Similarity threshold between 0.0 (very loose) and 1.0 (exact).
 *                            Default is 0.3 which allows moderate typo tolerance.
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class SearchUsingFuzzy
{
    /** @param array<int, string>|string $columns */
    public function __construct(
        public readonly array|string $columns,
        public readonly float $threshold = 0.3,
    ) {}
}
