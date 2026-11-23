<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reads the narration texts from YOUR existing MySQL database.
 *
 * The schema is never invented: the mapping (table + id/title/content
 * columns) comes from config/narration.php (.env), and when the configured
 * table does not exist the repository auto-detects a candidate by scanning
 * the real tables. Run `php artisan narration:inspect` to see the whole
 * database and pin the mapping in .env.
 *
 * This repository only ever SELECTs from the narration table; the optional
 * write-back of a validation status is a guarded single-row UPDATE that
 * only runs when the configured columns really exist.
 */
class NarrationRepository
{
    public const MAPPING_CACHE_KEY = 'narration:mapping';

    private ?array $mappingMemo = null;

    /**
     * Resolve the table/columns holding the narration texts.
     *
     * @return array{table: string, id: string, title: string, content: string, source: string, note: string|null}|null
     */
    public function resolveMapping(bool $fresh = false): ?array
    {
        if (! $fresh && $this->mappingMemo !== null) {
            return $this->mappingMemo;
        }

        if (! $fresh) {
            try {
                $cached = Cache::get(self::MAPPING_CACHE_KEY);
            } catch (\Throwable $e) {
                $cached = null;
            }

            if (is_array($cached)
                && isset($cached['table'], $cached['id'], $cached['title'], $cached['content'])
                && is_string($cached['table'])
                && $cached['table'] !== '') {
                return $this->mappingMemo = $cached;
            }
        }

        $mapping = $this->computeMapping();

        if ($mapping !== null) {
            try {
                Cache::put(self::MAPPING_CACHE_KEY, $mapping, now()->addMinutes(5));
            } catch (\Throwable $e) {
                // Cache store unavailable: the mapping still works per-request.
            }
        }

        return $this->mappingMemo = $mapping;
    }

    /**
     * @return array{mapping: array|null, rows: list<array{key: string, title: string, content: string}>, error: string|null}
     */
    public function listing(): array
    {
        $limit = max(1, (int) config('narration.limit', 500));

        try {
            DB::select('SELECT 1');
        } catch (\Throwable $e) {
            return ['mapping' => null, 'rows' => [], 'error' => 'MySQL connection failed: '.$e->getMessage()];
        }

        $mapping = $this->resolveMapping();

        if ($mapping === null) {
            return [
                'mapping' => null,
                'rows' => [],
                'error' => 'No narration table found. Run `php artisan narration:inspect`, then set '
                    .'NARRATION_TABLE / NARRATION_COLUMN_ID / NARRATION_COLUMN_TITLE / NARRATION_COLUMN_CONTENT in .env.',
            ];
        }

        try {
            $rows = $this->selectRows($mapping, $limit);
        } catch (\Throwable $e) {
            return [
                'mapping' => $mapping,
                'rows' => [],
                'error' => 'Could not read narration table `'.$mapping['table'].'`: '.$e->getMessage(),
            ];
        }

        $items = [];
        foreach ($rows as $row) {
            $vars = get_object_vars($row);
            $key = $vars[$mapping['id']] ?? null;
            $title = $vars[$mapping['title']] ?? null;
            $content = $vars[$mapping['content']] ?? null;

            if ($key === null) {
                continue;
            }

            $items[] = [
                'key' => (string) $key,
                'title' => ($title !== null && (string) $title !== '')
                    ? (string) $title
                    : mb_substr((string) ($content ?? ''), 0, 60),
                'content' => (string) ($content ?? ''),
            ];
        }

        return ['mapping' => $mapping, 'rows' => $items, 'error' => null];
    }

    /**
     * @return array{key: string, title: string, content: string}|null
     */
    public function findRow($key): ?array
    {
        $mapping = $this->resolveMapping();

        if ($mapping === null || $key === null || $key === '') {
            return null;
        }

        try {
            $row = DB::table($mapping['table'])
                ->select(
                    DB::raw('`'.$mapping['id'].'`'),
                    DB::raw('`'.$mapping['title'].'`'),
                    DB::raw('`'.$mapping['content'].'`')
                )
                ->whereRaw('`'.$mapping['id'].'` = ?', [$key])
                ->first();
        } catch (\Throwable $e) {
            return null;
        }

        if ($row === null) {
            return null;
        }

        $vars = get_object_vars($row);

        return [
            'key' => (string) ($vars[$mapping['id']] ?? ''),
            'title' => (string) ($vars[$mapping['title']] ?? ''),
            'content' => (string) ($vars[$mapping['content']] ?? ''),
        ];
    }

    /**
     * "Both" persistence, part 2: optionally write the validation status
     * (and audio URL) back onto the narration row itself. Every column is
     * checked with Schema::hasColumn() first, so a missing column is
     * skipped gracefully instead of breaking the Validate action.
     *
     * @return array{applied: bool, reason: string}|null
     */
    public function writeBack(string $narrationKey, string $statusValue, ?string $audioUrl): ?array
    {
        if (! config('narration.writeback.enabled')) {
            return null;
        }

        $mapping = $this->resolveMapping();

        if ($mapping === null || $narrationKey === '') {
            return ['applied' => false, 'reason' => 'No narration table or narration key to update.'];
        }

        try {
            $table = $mapping['table'];
            $statusCol = (string) config('narration.writeback.status_column', 'validation_status');
            $audioCol = (string) config('narration.writeback.audio_column', 'audio_file');

            $hasStatus = $statusCol !== '' && Schema::hasColumn($table, $statusCol);
            $hasAudio = $audioCol !== '' && Schema::hasColumn($table, $audioCol);

            if (! $hasStatus && ! $hasAudio) {
                return [
                    'applied' => false,
                    'reason' => 'Columns `'.$statusCol.'` / `'.$audioCol.'` do not exist on `'.$table
                        .'` - skipped (php artisan narration:inspect prints a suggested ALTER TABLE).',
                ];
            }

            $update = [];
            if ($hasStatus) {
                $update[$statusCol] = $statusValue;
            }
            if ($hasAudio && $audioUrl !== null && $audioUrl !== '') {
                $update[$audioCol] = $audioUrl;
            }

            if ($update === []) {
                return ['applied' => false, 'reason' => 'Nothing to update.'];
            }

            $affected = DB::table($table)
                ->whereRaw('`'.$mapping['id'].'` = ?', [$narrationKey])
                ->update($update);

            return [
                'applied' => $affected > 0,
                'reason' => $affected > 0
                    ? 'Updated row '.$narrationKey.' of `'.$table.'` ('.implode(', ', array_keys($update)).').'
                    : 'No row '.$narrationKey.' in `'.$table.'`.',
            ];
        } catch (\Throwable $e) {
            return ['applied' => false, 'reason' => 'Write-back failed: '.$e->getMessage()];
        }
    }

    /**
     * @return array{table: string, id: string, title: string, content: string, source: string, note: string|null}|null
     */
    private function computeMapping(): ?array
    {
        $configured = [
            'table' => (string) config('narration.table', 'narrations'),
            'id' => (string) config('narration.columns.id', 'id'),
            'title' => (string) config('narration.columns.title', 'title'),
            'content' => (string) config('narration.columns.content', 'content'),
        ];

        if ($this->tableHasColumns($configured['table'], [$configured['id'], $configured['title'], $configured['content']])) {
            return $configured + ['source' => 'config', 'note' => null];
        }

        return $this->autoDetect($configured['table']);
    }

    /**
     * Scan every real table and pick the best narration candidate.
     *
     * @return array{table: string, id: string, title: string, content: string, source: string, note: string|null}|null
     */
    private function autoDetect(string $configuredTable): ?array
    {
        try {
            $rows = DB::select('SHOW TABLES');
        } catch (\Throwable $e) {
            return null;
        }

        $tables = [];
        foreach ($rows as $row) {
            $vars = get_object_vars($row);
            if ($vars === []) {
                continue;
            }
            $table = (string) reset($vars);
            if ($table !== '') {
                $tables[] = $table;
            }
        }

        $skip = array_map('strtolower', [
            'migrations', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
            'password_reset_tokens', 'personal_access_tokens', 'narration_validations',
        ]);

        $best = null;
        $bestScore = 0;

        foreach ($tables as $table) {
            if (! preg_match('/^[A-Za-z0-9_]+$/', $table) || in_array(strtolower($table), $skip, true)) {
                continue;
            }

            try {
                $columns = DB::select('SHOW FULL COLUMNS FROM `'.$table.'`');
            } catch (\Throwable $e) {
                continue;
            }

            $id = null;
            $content = null;
            $contentScore = 0.0;
            $title = null;

            foreach ($columns as $column) {
                $name = (string) ($column->Field ?? '');
                $type = strtolower((string) ($column->Type ?? ''));
                $key = (string) ($column->Key ?? '');

                if ($name === '' || ! preg_match('/^[A-Za-z0-9_]+$/', $name)) {
                    continue;
                }

                if ($key === 'PRI' && $id === null) {
                    $id = $name;
                } elseif ($name === 'id' && $id === null) {
                    $id = $name;
                }

                $isLongText = str_contains($type, 'text') && ! str_contains($type, 'tinytext');
                $isWideVarchar = (bool) preg_match('/^(var)?char\((\d{3,})\)/', $type)
                    && (int) preg_replace('/[^0-9]/', '', $type) >= 500;

                if ($isLongText || $isWideVarchar) {
                    $score = 0.0;
                    if (str_contains($type, 'longtext')) {
                        $score += 3.0;
                    } elseif (str_contains($type, 'mediumtext')) {
                        $score += 2.0;
                    } elseif (str_contains($type, 'text')) {
                        $score += 1.0;
                    }

                    $lowerName = strtolower($name);
                    if (in_array($lowerName, ['content', 'text', 'body', 'narration', 'script', 'story', 'full_text', 'content_text', 'body_text', 'narration_text'], true)) {
                        $score += 2.0;
                    } elseif (preg_match('/(content|narration|text|body|script|story|passage)/', $lowerName)) {
                        $score += 1.0;
                    }

                    if ($score > $contentScore) {
                        $contentScore = $score;
                        $content = $name;
                    }
                }

                if ($title === null) {
                    $lowerName = strtolower($name);
                    $isString = str_contains($type, 'char') || str_contains($type, 'text');
                    if ($isString && in_array($lowerName, ['title', 'name', 'label', 'heading', 'headline', 'subject', 'caption', 'summary'], true)) {
                        $title = $name;
                    }
                }
            }

            if ($id === null || $content === null) {
                continue;
            }

            $score = 1 + $contentScore;
            if ($title !== null) {
                $score += 3;
            }

            $lowerTable = strtolower($table);
            if (preg_match('/(narration|script|story|text|article|voiceover|voice_over)/', $lowerTable)) {
                $score += 3;
            } elseif (str_contains($lowerTable, 'content')) {
                $score += 2;
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = [
                    'table' => $table,
                    'id' => $id,
                    'title' => $title ?? $id,
                    'content' => $content,
                    'source' => 'auto',
                    'note' => 'The configured table `'.$configuredTable.'` was not found, so this table was auto-detected. '
                        .'Pin the mapping in .env (NARRATION_TABLE, NARRATION_COLUMN_ID, NARRATION_COLUMN_TITLE, NARRATION_COLUMN_CONTENT).',
                ];
            }
        }

        return $best;
    }

    /**
     * @param  list<string>  $columns
     */
    private function tableHasColumns(string $table, array $columns): bool
    {
        if (! preg_match('/^[A-Za-z0-9_]+$/', $table) || $table === '') {
            return false;
        }

        try {
            if (! Schema::hasTable($table)) {
                return false;
            }
            $existing = Schema::getColumnListing($table);
        } catch (\Throwable $e) {
            return false;
        }

        foreach ($columns as $column) {
            if (! is_string($column) || $column === '' || ! preg_match('/^[A-Za-z0-9_]+$/', $column)) {
                return false;
            }
            if (! in_array($column, $existing, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function selectRows(array $mapping, int $limit)
    {
        $orderColumn = (string) (config('narration.order_column') ?: $mapping['id']);
        if (! preg_match('/^[A-Za-z0-9_]+$/', $orderColumn)) {
            $orderColumn = $mapping['id'];
        }
        $orderDir = strtolower((string) config('narration.order_dir', 'asc')) === 'desc' ? 'desc' : 'asc';

        return DB::table($mapping['table'])
            ->select(
                DB::raw('`'.$mapping['id'].'`'),
                DB::raw('`'.$mapping['title'].'`'),
                DB::raw('`'.$mapping['content'].'`')
            )
            ->orderByRaw('`'.$orderColumn.'` '.$orderDir)
            ->limit($limit)
            ->get();
    }
}
