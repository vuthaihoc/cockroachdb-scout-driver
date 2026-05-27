<?php

declare(strict_types=1);

namespace Hocvt\CrdbScout\Tests\Unit;

use Hocvt\CrdbScout\Attributes\SearchUsingExact;
use Hocvt\CrdbScout\Attributes\SearchUsingFuzzy;
use Hocvt\CrdbScout\Attributes\SearchUsingTrigram;
use Hocvt\CrdbScout\Engines\CrdbEngine;
use Hocvt\CrdbScout\Tests\Fixtures\ProductModel;
use Hocvt\CrdbScout\Tests\Fixtures\ProductModelNoAttributes;
use Hocvt\CrdbScout\Tests\TestCase;
use Laravel\Scout\Builder;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\DatabaseEngine;
use ReflectionMethod;

uses(TestCase::class);

// ─── Attribute Tests ──────────────────────────────────────────────────────────

it('SearchUsingTrigram is a valid PHP attribute', function () {
    $ref = new \ReflectionClass(SearchUsingTrigram::class);
    expect($ref->getAttributes(\Attribute::class))->not->toBeEmpty();
});

it('SearchUsingFuzzy is a valid PHP attribute', function () {
    $ref = new \ReflectionClass(SearchUsingFuzzy::class);
    expect($ref->getAttributes(\Attribute::class))->not->toBeEmpty();
});

it('SearchUsingExact is a valid PHP attribute', function () {
    $ref = new \ReflectionClass(SearchUsingExact::class);
    expect($ref->getAttributes(\Attribute::class))->not->toBeEmpty();
});

it('SearchUsingFuzzy has correct default threshold', function () {
    $attr = new SearchUsingFuzzy(['title']);
    expect($attr->threshold)->toBe(0.3);
});

it('SearchUsingFuzzy accepts custom threshold', function () {
    $attr = new SearchUsingFuzzy(['title'], 0.6);
    expect($attr->threshold)->toBe(0.6);
});

it('SearchUsingFuzzy accepts string column', function () {
    $attr = new SearchUsingFuzzy('title');
    expect($attr->columns)->toBe('title');
});

it('SearchUsingTrigram stores columns correctly', function () {
    $attr = new SearchUsingTrigram(['title', 'tags']);
    expect($attr->columns)->toBe(['title', 'tags']);
});

it('SearchUsingExact stores columns correctly', function () {
    $attr = new SearchUsingExact(['status', 'type']);
    expect($attr->columns)->toBe(['status', 'type']);
});

// ─── Engine Registration ──────────────────────────────────────────────────────

it('registers the crdb engine', function () {
    $engine = app(EngineManager::class)->engine('crdb');
    expect($engine)->toBeInstanceOf(CrdbEngine::class);
});

it('CrdbEngine extends DatabaseEngine', function () {
    $engine = new CrdbEngine;
    expect($engine)->toBeInstanceOf(DatabaseEngine::class);
});

it('SEARCH_IN_FIELDS_KEY constant has expected value', function () {
    expect(CrdbEngine::SEARCH_IN_FIELDS_KEY)->toBe('__crdb_search_in_fields');
});

// ─── Config ───────────────────────────────────────────────────────────────────

it('loads package config with correct defaults', function () {
    expect(config('scout-crdb.default_fuzzy_threshold'))->toBe(0.3);
    expect(config('scout-crdb.connection'))->toBeNull();
});

// ─── Macro Registration ───────────────────────────────────────────────────────

it('registers the searchInFields macro on Builder', function () {
    expect(Builder::hasMacro('searchInFields'))->toBeTrue();
});

it('searchInFields throws RuntimeException when engine is not CrdbEngine', function () {
    $model = new ProductModel;

    // The default engine in test env is 'crdb', so we temporarily change it
    // to 'collection' to trigger the guard.
    config(['scout.driver' => 'collection']);

    expect(fn () => $model->search('test')->searchInFields(['title']))
        ->toThrow(\RuntimeException::class, 'searchInFields() is only supported by the CockroachDB Scout engine');
});

it('searchInFields stores fields under the reserved key when using CrdbEngine', function () {
    config(['scout.driver' => 'crdb']);

    $builder = (new ProductModel)->search('test');
    $builder->searchInFields(['title', 'content']);

    expect($builder->wheres[CrdbEngine::SEARCH_IN_FIELDS_KEY])->toBe(['title', 'content']);
});

// ─── Engine Attribute Resolution ──────────────────────────────────────────────

it('resolves trigram columns from attribute via reflection', function () {
    $engine = new CrdbEngine;
    $builder = new Builder(new ProductModel, 'test');

    $method = new ReflectionMethod($engine, 'getTrigramColumns');
    $method->setAccessible(true);

    expect($method->invoke($engine, $builder))->toBe(['tags']);
});

it('resolves exact columns from attribute via reflection', function () {
    $engine = new CrdbEngine;
    $builder = new Builder(new ProductModel, 'test');

    $method = new ReflectionMethod($engine, 'getExactColumns');
    $method->setAccessible(true);

    expect($method->invoke($engine, $builder))->toBe(['status']);
});

it('resolves fuzzy data from attribute via reflection', function () {
    $engine = new CrdbEngine;
    $builder = new Builder(new ProductModel, 'test');

    $method = new ReflectionMethod($engine, 'getFuzzyData');
    $method->setAccessible(true);

    expect($method->invoke($engine, $builder))->toBe(['title' => 0.4]);
});

it('shouldOrderByRelevance is true when fulltext columns exist', function () {
    $engine = new CrdbEngine;
    $builder = new Builder(new ProductModel, 'iphone');

    $method = new ReflectionMethod($engine, 'shouldOrderByRelevance');
    $method->setAccessible(true);

    expect($method->invoke($engine, $builder))->toBeTrue();
});

it('shouldOrderByRelevance is false when explicit orders exist', function () {
    $engine = new CrdbEngine;
    $builder = new Builder(new ProductModel, 'iphone');
    $builder->orderBy('title');

    $method = new ReflectionMethod($engine, 'shouldOrderByRelevance');
    $method->setAccessible(true);

    expect($method->invoke($engine, $builder))->toBeFalse();
});

it('shouldOrderByRelevance is false when no fulltext or fuzzy columns', function () {
    $engine = new CrdbEngine;
    $builder = new Builder(new ProductModelNoAttributes, 'iphone');

    $method = new ReflectionMethod($engine, 'shouldOrderByRelevance');
    $method->setAccessible(true);

    expect($method->invoke($engine, $builder))->toBeFalse();
});
