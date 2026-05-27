<?php

declare(strict_types=1);

namespace Hocvt\CrdbScout\Tests\Fixtures;

use Hocvt\CrdbScout\Attributes\SearchUsingExact;
use Hocvt\CrdbScout\Attributes\SearchUsingFuzzy;
use Hocvt\CrdbScout\Attributes\SearchUsingTrigram;
use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Attributes\SearchUsingFullText;
use Laravel\Scout\Attributes\SearchUsingPrefix;
use Laravel\Scout\Searchable;

/**
 * Fixture model with all search attribute types declared.
 * Used for unit testing attribute resolution in CrdbEngine.
 */
class ProductModel extends Model
{
    use Searchable;

    protected $table = 'products';

    #[SearchUsingFullText(['content'], ['language' => 'simple'])]
    #[SearchUsingFuzzy(['title'], 0.4)]
    #[SearchUsingTrigram(['tags'])]
    #[SearchUsingPrefix(['sku'])]
    #[SearchUsingExact(['status'])]
    public function toSearchableArray(): array
    {
        return [
            'content' => $this->content ?? '',
            'title' => $this->title ?? '',
            'tags' => $this->tags ?? '',
            'sku' => $this->sku ?? '',
            'status' => $this->status ?? '',
        ];
    }
}
