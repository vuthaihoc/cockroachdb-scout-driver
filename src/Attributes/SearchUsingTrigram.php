<?php

declare(strict_types=1);

namespace Hocvt\CrdbScout\Attributes;

use Attribute;

/**
 * Mark columns to be searched using ILIKE '%keyword%' with a GIN Trigram index.
 * Best used when the column has a GIN trigram index (gin_trgm_ops).
 *
 * Example migration:
 *   CREATE INDEX ON products USING GIN (title gin_trgm_ops);
 *
 * Usage:
 *   #[SearchUsingTrigram(['title', 'tags'])]
 *   public function toSearchableArray(): array { ... }
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class SearchUsingTrigram
{
    /** @param array<int, string>|string $columns */
    public function __construct(
        public readonly array|string $columns,
    ) {}
}
