<?php

declare(strict_types=1);

namespace Hocvt\CrdbScout\Attributes;

use Attribute;

/**
 * Mark columns to be searched using exact match (col = ?).
 * Best suited for columns with a regular B-Tree or GIN index where you want
 * exact value matching instead of LIKE patterns.
 *
 * Usage:
 *   #[SearchUsingExact(['status', 'category_id'])]
 *   public function toSearchableArray(): array { ... }
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class SearchUsingExact
{
    /** @param array<int, string>|string $columns */
    public function __construct(
        public readonly array|string $columns,
    ) {}
}
