<?php

declare(strict_types=1);

namespace Hocvt\CrdbScout\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Searchable;

/**
 * Fixture model with no Scout search attributes.
 * Represents the default/exact-match fallback case.
 */
class ProductModelNoAttributes extends Model
{
    use Searchable;

    protected $table = 'products';

    public function toSearchableArray(): array
    {
        return [
            'name' => $this->name ?? '',
            'status' => $this->status ?? '',
        ];
    }
}
