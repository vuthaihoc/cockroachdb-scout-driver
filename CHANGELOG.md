# Changelog

All notable changes to `vuthaihoc/scout-crdb-driver` will be documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- `CrdbEngine` — extends Laravel Scout's `DatabaseEngine` with CockroachDB-optimised search strategies
- `SearchUsingTrigram` attribute — ILIKE `'%keyword%'` using GIN Trigram index (`gin_trgm_ops`)
- `SearchUsingFuzzy` attribute — `word_similarity() >= threshold` using GIN Trigram index
- `SearchUsingExact` attribute — exact match `col = ?` using B-Tree or GIN index
- `searchInFields(array $fields)` macro on `Laravel\Scout\Builder` — crdb-only field scoping
- `scout:crdb-indexes {model}` Artisan command — outputs `CREATE INDEX` SQL or a migration stub
- Support for Laravel Scout `^10.0 | ^11.0`
- Support for Laravel `^11.0 | ^12.0 | ^13.0`
