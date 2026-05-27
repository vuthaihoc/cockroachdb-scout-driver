<?php

declare(strict_types=1);

namespace Hocvt\CrdbScout\Commands;

use Hocvt\CrdbScout\Attributes\SearchUsingExact;
use Hocvt\CrdbScout\Attributes\SearchUsingFuzzy;
use Hocvt\CrdbScout\Attributes\SearchUsingTrigram;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Laravel\Scout\Attributes\SearchUsingFullText;
use Laravel\Scout\Attributes\SearchUsingPrefix;
use ReflectionMethod;

/**
 * Prints recommended CockroachDB CREATE INDEX statements for a Scout-enabled model.
 * Reads PHP Attributes from toSearchableArray() to determine the index type per column.
 */
class CrdbIndexesCommand extends Command
{
    protected $signature = 'scout:crdb-indexes
                            {model : Model FQCN or short name under App\\Models (e.g. "Song" or "App\\Models\\Song")}
                            {--format=sql : Output format: sql or migration}';

    protected $description = 'Display CockroachDB CREATE INDEX statements inferred from a Scout model\'s PHP Attributes';

    public function handle(): int
    {
        $modelClass = $this->resolveModelClass($this->argument('model'));

        if ($modelClass === null) {
            $this->error("Model [{$this->argument('model')}] not found. Try passing the full FQCN.");

            return self::FAILURE;
        }

        if (! method_exists($modelClass, 'toSearchableArray')) {
            $this->error("Model [{$modelClass}] does not use the Laravel\\Scout\\Searchable trait.");

            return self::FAILURE;
        }

        $model = new $modelClass;
        $table = $model->getTable();
        $columns = array_keys($model->toSearchableArray());
        $reflection = new ReflectionMethod($model, 'toSearchableArray');

        // Resolve per-column strategies from PHP Attributes.
        $fullTextData = $this->readFullTextData($reflection);     // column => options[]
        $fuzzyData = $this->readFuzzyData($reflection);           // column => threshold
        $trigramColumns = $this->readColumns($reflection, SearchUsingTrigram::class);
        $prefixColumns = $this->readColumns($reflection, SearchUsingPrefix::class);
        $exactColumns = $this->readColumns($reflection, SearchUsingExact::class);

        // Columns with no explicit attribute fall back to exact-match (B-Tree).
        $explicit = array_unique(array_merge(
            array_keys($fullTextData),
            array_keys($fuzzyData),
            $trigramColumns,
            $prefixColumns,
            $exactColumns,
        ));
        $defaultColumns = array_values(array_diff($columns, $explicit));

        return match ($this->option('format')) {
            'migration' => $this->outputMigration($modelClass, $table, $fullTextData, $fuzzyData, $trigramColumns, $prefixColumns, $exactColumns, $defaultColumns),
            default => $this->outputSql($modelClass, $table, $fullTextData, $fuzzyData, $trigramColumns, $prefixColumns, $exactColumns, $defaultColumns),
        };
    }

    // ─── SQL Output ───────────────────────────────────────────────────────────

    private function outputSql(
        string $modelClass,
        string $table,
        array $fullTextData,
        array $fuzzyData,
        array $trigramColumns,
        array $prefixColumns,
        array $exactColumns,
        array $defaultColumns,
    ): int {
        $needsTrigram = count($fuzzyData) > 0 || count($trigramColumns) > 0;
        $needsFullText = count($fullTextData) > 0;

        $this->newLine();
        $this->line('  <fg=blue;options=bold>CockroachDB Index Recommendations</>');
        $this->line('  ─────────────────────────────────────────────────────');
        $this->comment("  Model : {$modelClass}");
        $this->comment("  Table : {$table}");
        $this->newLine();

        // Prerequisites
        if ($needsTrigram || $needsFullText) {
            $this->line('<fg=yellow>-- Prerequisites</>');
            if ($needsTrigram) {
                $this->line('CREATE EXTENSION IF NOT EXISTS pg_trgm;');
                $this->line('<fg=gray>  -- Required for: Trigram (ILIKE) and Fuzzy (word_similarity)</>');
            }
            $this->newLine();
        }

        // Full-text
        foreach ($fullTextData as $column => $options) {
            $language = $options['language'] ?? 'english';
            $indexName = "{$table}_{$column}_fts_idx";
            $this->line("<fg=yellow>-- [full-text]</> {$column}  |  language: <fg=cyan>{$language}</>");
            $this->line("CREATE INDEX IF NOT EXISTS {$indexName}");
            $this->line("    ON \"{$table}\" USING GIN (to_tsvector('{$language}', \"{$column}\"));");
            $this->newLine();
        }

        // Fuzzy (GIN trigram — also covers ILIKE)
        foreach ($fuzzyData as $column => $threshold) {
            $indexName = "{$table}_{$column}_trgm_idx";
            $this->line("<fg=yellow>-- [fuzzy]</> {$column}  |  threshold: <fg=cyan>{$threshold}</>  <fg=gray>(also supports ILIKE '%x%')</>");
            $this->line("CREATE INDEX IF NOT EXISTS {$indexName}");
            $this->line("    ON \"{$table}\" USING GIN (\"{$column}\" gin_trgm_ops);");
            $this->newLine();
        }

        // Trigram (deduplicated — skip if already covered by fuzzy above)
        foreach (array_diff($trigramColumns, array_keys($fuzzyData)) as $column) {
            $indexName = "{$table}_{$column}_trgm_idx";
            $this->line("<fg=yellow>-- [trigram]</> {$column}  |  supports ILIKE '%keyword%'");
            $this->line("CREATE INDEX IF NOT EXISTS {$indexName}");
            $this->line("    ON \"{$table}\" USING GIN (\"{$column}\" gin_trgm_ops);");
            $this->newLine();
        }

        // Prefix (B-Tree)
        foreach ($prefixColumns as $column) {
            $indexName = "{$table}_{$column}_prefix_idx";
            $this->line("<fg=yellow>-- [prefix]</> {$column}  |  supports ILIKE 'keyword%'");
            $this->line("CREATE INDEX IF NOT EXISTS {$indexName}");
            $this->line("    ON \"{$table}\" (\"{$column}\" ASC);");
            $this->newLine();
        }

        // Exact match (B-Tree)
        foreach ($exactColumns as $column) {
            $indexName = "{$table}_{$column}_exact_idx";
            $this->line("<fg=yellow>-- [exact]</> {$column}  |  supports col = ?");
            $this->line("CREATE INDEX IF NOT EXISTS {$indexName}");
            $this->line("    ON \"{$table}\" (\"{$column}\");");
            $this->newLine();
        }

        // Default / no-attribute columns
        if (count($defaultColumns) > 0) {
            $this->line('<fg=yellow>-- Default columns (no attribute → exact match fallback)</>');
            foreach ($defaultColumns as $column) {
                $indexName = "{$table}_{$column}_idx";
                $this->line("<fg=yellow>-- [default/exact]</> {$column}");
                $this->line("CREATE INDEX IF NOT EXISTS {$indexName}");
                $this->line("    ON \"{$table}\" (\"{$column}\");");
                $this->newLine();
            }
        }

        // Summary table
        $this->printSummaryTable($table, $fullTextData, $fuzzyData, $trigramColumns, $prefixColumns, $exactColumns, $defaultColumns);

        return self::SUCCESS;
    }

    private function printSummaryTable(
        string $table,
        array $fullTextData,
        array $fuzzyData,
        array $trigramColumns,
        array $prefixColumns,
        array $exactColumns,
        array $defaultColumns,
    ): void {
        $rows = [];

        foreach (array_keys($fullTextData) as $col) {
            $lang = $fullTextData[$col]['language'] ?? 'english';
            $rows[] = [$col, 'full-text', "GIN to_tsvector('{$lang}')", "{$table}_{$col}_fts_idx"];
        }
        foreach ($fuzzyData as $col => $threshold) {
            $rows[] = [$col, "fuzzy (≥{$threshold})", 'GIN gin_trgm_ops', "{$table}_{$col}_trgm_idx"];
        }
        foreach (array_diff($trigramColumns, array_keys($fuzzyData)) as $col) {
            $rows[] = [$col, 'trigram', 'GIN gin_trgm_ops', "{$table}_{$col}_trgm_idx"];
        }
        foreach ($prefixColumns as $col) {
            $rows[] = [$col, 'prefix', 'B-Tree ASC', "{$table}_{$col}_prefix_idx"];
        }
        foreach ($exactColumns as $col) {
            $rows[] = [$col, 'exact', 'B-Tree', "{$table}_{$col}_exact_idx"];
        }
        foreach ($defaultColumns as $col) {
            $rows[] = [$col, 'default/exact', 'B-Tree', "{$table}_{$col}_idx"];
        }

        $this->newLine();
        $this->line('  <fg=blue>Summary</>');
        $this->table(
            ['Column', 'Strategy', 'Index Type', 'Index Name'],
            $rows,
        );
    }

    // ─── Migration Output ─────────────────────────────────────────────────────

    private function outputMigration(
        string $modelClass,
        string $table,
        array $fullTextData,
        array $fuzzyData,
        array $trigramColumns,
        array $prefixColumns,
        array $exactColumns,
        array $defaultColumns,
    ): int {
        $needsTrigram = count($fuzzyData) > 0 || count($trigramColumns) > 0;
        $date = now()->format('Y_m_d_His');
        $className = 'Add'.Str::studly($table).'CrdbSearchIndexes';

        $up = [];
        $down = [];
        $allIndexNames = [];

        if ($needsTrigram) {
            $up[] = "        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');";
            $up[] = '';
        }

        foreach ($fullTextData as $column => $options) {
            $language = $options['language'] ?? 'english';
            $idx = "{$table}_{$column}_fts_idx";
            $allIndexNames[] = $idx;
            $up[] = "        // [full-text] {$column} | language: {$language}";
            $up[] = "        DB::statement('CREATE INDEX IF NOT EXISTS {$idx} ON \"{$table}\" USING GIN (to_tsvector(\'{$language}\', \"{$column}\"))');";
            $up[] = '';
            $down[] = "        DB::statement('DROP INDEX IF EXISTS {$idx}');";
        }

        foreach ($fuzzyData as $column => $threshold) {
            $idx = "{$table}_{$column}_trgm_idx";
            $allIndexNames[] = $idx;
            $up[] = "        // [fuzzy] {$column} | threshold: {$threshold}";
            $up[] = "        DB::statement('CREATE INDEX IF NOT EXISTS {$idx} ON \"{$table}\" USING GIN (\"{$column}\" gin_trgm_ops)');";
            $up[] = '';
            $down[] = "        DB::statement('DROP INDEX IF EXISTS {$idx}');";
        }

        foreach (array_diff($trigramColumns, array_keys($fuzzyData)) as $column) {
            $idx = "{$table}_{$column}_trgm_idx";
            $allIndexNames[] = $idx;
            $up[] = "        // [trigram] {$column}";
            $up[] = "        DB::statement('CREATE INDEX IF NOT EXISTS {$idx} ON \"{$table}\" USING GIN (\"{$column}\" gin_trgm_ops)');";
            $up[] = '';
            $down[] = "        DB::statement('DROP INDEX IF EXISTS {$idx}');";
        }

        foreach ($prefixColumns as $column) {
            $idx = "{$table}_{$column}_prefix_idx";
            $allIndexNames[] = $idx;
            $up[] = "        // [prefix] {$column}";
            $up[] = "        DB::statement('CREATE INDEX IF NOT EXISTS {$idx} ON \"{$table}\" (\"{$column}\" ASC)');";
            $up[] = '';
            $down[] = "        DB::statement('DROP INDEX IF EXISTS {$idx}');";
        }

        foreach (array_merge($exactColumns, $defaultColumns) as $column) {
            $suffix = in_array($column, $exactColumns) ? 'exact' : '';
            $idx = $suffix ? "{$table}_{$column}_{$suffix}_idx" : "{$table}_{$column}_idx";
            $allIndexNames[] = $idx;
            $label = in_array($column, $exactColumns) ? 'exact' : 'default/exact';
            $up[] = "        // [{$label}] {$column}";
            $up[] = "        DB::statement('CREATE INDEX IF NOT EXISTS {$idx} ON \"{$table}\" (\"{$column}\")');";
            $up[] = '';
            $down[] = "        DB::statement('DROP INDEX IF EXISTS {$idx}');";
        }

        $upBody = implode("\n", $up);
        $downBody = implode("\n", $down);

        $stub = <<<PHP
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Suggested filename: {$date}_{$className}.php
// Model: {$modelClass} | Table: {$table}

return new class extends Migration
{
    public function up(): void
    {
{$upBody}
    }

    public function down(): void
    {
{$downBody}
    }
};
PHP;

        $this->line($stub);

        return self::SUCCESS;
    }

    // ─── Attribute Readers ────────────────────────────────────────────────────

    /**
     * @return array<string, array<string, mixed>> column → options array
     */
    private function readFullTextData(ReflectionMethod $reflection): array
    {
        $result = [];

        foreach ($reflection->getAttributes(SearchUsingFullText::class) as $attribute) {
            $args = $attribute->getArguments();
            $columns = Arr::wrap($args[0]);
            $options = $args[1] ?? [];

            foreach ($columns as $column) {
                $result[$column] = $options;
            }
        }

        return $result;
    }

    /**
     * @return array<string, float> column → threshold
     */
    private function readFuzzyData(ReflectionMethod $reflection): array
    {
        $result = [];

        foreach ($reflection->getAttributes(SearchUsingFuzzy::class) as $attribute) {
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
     * @param  class-string  $attributeClass
     * @return array<int, string>
     */
    private function readColumns(ReflectionMethod $reflection, string $attributeClass): array
    {
        $columns = [];

        foreach ($reflection->getAttributes($attributeClass) as $attribute) {
            $columns = array_merge($columns, Arr::wrap($attribute->getArguments()[0]));
        }

        return array_values(array_unique($columns));
    }

    // ─── Model Resolution ─────────────────────────────────────────────────────

    private function resolveModelClass(string $name): ?string
    {
        // Already a FQCN.
        if (class_exists($name)) {
            return $name;
        }

        // Try common namespaces.
        foreach (['App\\Models\\', 'App\\'] as $prefix) {
            $candidate = $prefix.$name;
            if (class_exists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
