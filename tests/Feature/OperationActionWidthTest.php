<?php

namespace Tests\Feature;

use App\Services\OperationHistory;
use Tests\TestCase;

/**
 * Guards the width of every `action` column that records an audit row.
 *
 * SQLite ignores a declared varchar length, so an action longer than the column
 * still inserts locally while PostgreSQL rejects it - and because the audit row
 * is written inside the request transaction, the whole action rolls back with a
 * 500. That is how every agent-upgrade request failed in production while all
 * 17 upgrade tests were green.
 *
 * SQLite's `Schema::getColumns()` reports a bare `varchar` with no length, so
 * the effective width is replayed from the migrations instead.
 */
class OperationActionWidthTest extends TestCase
{
    private const int MINIMUM_WIDTH = 32;

    public function test_every_operation_table_has_a_wide_enough_action_column(): void
    {
        $widths = $this->effectiveWidths();

        $this->assertNotEmpty($widths, '没有找到任何带 action 列的审计表。');
        foreach ($widths as $table => $width) {
            $this->assertGreaterThanOrEqual(
                self::MINIMUM_WIDTH,
                $width,
                "表 {$table} 的 action 列宽度是 {$width}，审计动作需要至少 ".self::MINIMUM_WIDTH.' 字符；PostgreSQL 会拒绝超长值。',
            );
        }
    }

    public function test_every_recorded_action_fits_the_column(): void
    {
        $longest = collect(array_keys(OperationHistory::ACTIONS))
            ->sortByDesc(fn (string $action): int => strlen($action))
            ->first();

        $this->assertLessThanOrEqual(self::MINIMUM_WIDTH, strlen($longest), "审计动作 {$longest} 超过 ".self::MINIMUM_WIDTH.' 字符。');
    }

    /**
     * Replays the migrations in filename order, so a later `->change()` wins
     * over the width a table was created with.
     *
     * @return array<string, int>
     */
    private function effectiveWidths(): array
    {
        $files = glob(database_path('migrations/*.php')) ?: [];
        sort($files);
        $widths = [];

        foreach ($files as $file) {
            // Only `up()` describes what the schema becomes; `down()` restores the
            // old widths and would otherwise overwrite every value replayed above.
            $contents = $this->upBody((string) file_get_contents($file));

            foreach ($this->blocks($contents, 'Schema::create') as [$table, $body]) {
                if (preg_match("/\\\$table->string\('action'(?:,\s*(\d+))?\)/", $body, $match) === 1) {
                    $widths[$table] = $this->width($match[1] ?? '');
                }
            }

            foreach ($this->blocks($contents, 'Schema::table') as [$table, $body]) {
                if (preg_match("/string\('action'(?:,\s*(\d+))?\)\s*->change\(\)/", $body, $match) === 1) {
                    $widths[$table] = $this->width($match[1] ?? '');
                }
            }
        }

        return $widths;
    }

    /**
     * The body of `up()`: the only part of a migration that describes the
     * schema this application runs against.
     */
    private function upBody(string $contents): string
    {
        $start = strpos($contents, 'function up');
        if ($start === false) {
            return '';
        }

        $open = strpos($contents, '{', $start);
        if ($open === false) {
            return '';
        }

        $depth = 0;
        $length = strlen($contents);
        for ($i = $open; $i < $length; $i++) {
            if ($contents[$i] === '{') {
                $depth++;
            } elseif ($contents[$i] === '}' && --$depth === 0) {
                return substr($contents, $open, $i - $open + 1);
            }
        }

        return '';
    }

    /**
     * Yields the table name and the brace-balanced body of every call to
     * `$method('name', function (...) { ... })`.
     *
     * A plain regex cannot do this: `plans` and `plan_operations` are two calls
     * in one file, so a greedy scan attributes the second table's action column
     * to the first table.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function blocks(string $contents, string $method): array
    {
        $blocks = [];
        $offset = 0;

        while (($position = strpos($contents, $method."('", $offset)) !== false) {
            $nameStart = $position + strlen($method) + 2;
            $nameEnd = strpos($contents, "'", $nameStart);
            if ($nameEnd === false) {
                break;
            }

            $open = strpos($contents, '{', $nameEnd);
            if ($open === false) {
                break;
            }

            $depth = 0;
            $close = $open;
            $length = strlen($contents);
            for ($i = $open; $i < $length; $i++) {
                if ($contents[$i] === '{') {
                    $depth++;
                } elseif ($contents[$i] === '}' && --$depth === 0) {
                    $close = $i;
                    break;
                }
            }

            $blocks[] = [
                substr($contents, $nameStart, $nameEnd - $nameStart),
                substr($contents, $open, $close - $open + 1),
            ];
            $offset = $close + 1;
        }

        return $blocks;
    }

    private function width(string $declared): int
    {
        // A missing length means Laravel's default of 255.
        return $declared !== '' ? (int) $declared : 255;
    }
}
