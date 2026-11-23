<?php

namespace App\Console\Commands;

use App\Services\NarrationRepository;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Inspect the existing MySQL database: lists every table with its columns,
 * resolves (or suggests) the narration mapping, shows sample rows and
 * prints suggested .env lines. Read-only - it never modifies anything.
 */
class InspectNarrationDatabase extends Command
{
    protected $signature = 'narration:inspect
                            {--samples=3 : Number of sample rows to print for the resolved table}';

    protected $description = 'Inspect the existing MySQL database (tables, columns, narration mapping suggestions). Read-only.';

    public function handle(NarrationRepository $narrations): int
    {
        $this->info('Livliv Narration Manager - database inspection (read-only)');
        $this->newLine();

        // ------------------------------------------------------------------
        // 1. Connection
        // ------------------------------------------------------------------
        try {
            DB::select('SELECT 1');
        } catch (\Throwable $e) {
            $this->error('MySQL connection failed: '.$e->getMessage());
            $this->line('Check DB_CONNECTION / DB_HOST / DB_PORT / DB_DATABASE / DB_USERNAME / DB_PASSWORD in .env');

            return Command::FAILURE;
        }

        $connection = config('database.default');
        $database = (string) config('database.connections.'.$connection.'.database');
        $this->info('Connected to MySQL database: '.($database !== '' ? $database : '(default)'));
        $this->newLine();

        // ------------------------------------------------------------------
        // 2. Current configuration
        // ------------------------------------------------------------------
        $this->line('Configured mapping (config/narration.php / .env):');
        $this->table(['Setting', 'Value'], [
            ['NARRATION_TABLE', (string) config('narration.table')],
            ['NARRATION_COLUMN_ID', (string) config('narration.columns.id')],
            ['NARRATION_COLUMN_TITLE', (string) config('narration.columns.title')],
            ['NARRATION_COLUMN_CONTENT', (string) config('narration.columns.content')],
            ['NARRATION_WRITEBACK', config('narration.writeback.enabled') ? 'true' : 'false'],
            ['NARRATION_STATUS_COLUMN', (string) config('narration.writeback.status_column')],
            ['NARRATION_AUDIO_COLUMN', (string) config('narration.writeback.audio_column')],
        ]);
        $this->newLine();

        // ------------------------------------------------------------------
        // 3. Resolved mapping
        // ------------------------------------------------------------------
        $mapping = $narrations->resolveMapping(true);

        if ($mapping === null) {
            $this->warn('No narration mapping could be resolved (no suitable table found).');
            $this->line('Set NARRATION_TABLE / NARRATION_COLUMN_* in .env to point at your texts.');
        } else {
            if ($mapping['source'] === 'auto') {
                $this->warn('Mapping auto-detected: table `'.$mapping['table'].'` '
                    .'(id: '.$mapping['id'].', title: '.$mapping['title'].', text: '.$mapping['content'].')');
                if (is_string($mapping['note'])) {
                    $this->line($mapping['note']);
                }
                $this->newLine();
                $this->line('Pin it in .env for stability:');
                $this->line('  NARRATION_TABLE='.$mapping['table']);
                $this->line('  NARRATION_COLUMN_ID='.$mapping['id']);
                $this->line('  NARRATION_COLUMN_TITLE='.$mapping['title']);
                $this->line('  NARRATION_COLUMN_CONTENT='.$mapping['content']);
            } else {
                $this->info('Configured mapping is valid: table `'.$mapping['table'].'` '
                    .'(id: '.$mapping['id'].', title: '.$mapping['title'].', text: '.$mapping['content'].')');
            }
        }
        $this->newLine();

        // ------------------------------------------------------------------
        // 4. All tables with columns and row estimates
        // ------------------------------------------------------------------
        $this->line('All tables in this database:');

        $rows = DB::select('SHOW TABLES');
        $tables = [];
        foreach ($rows as $row) {
            $vars = get_object_vars($row);
            if ($vars !== []) {
                $tables[] = (string) reset($vars);
            }
        }

        $counts = [];
        try {
            foreach (DB::select(
                'SELECT TABLE_NAME AS t, TABLE_ROWS AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
            ) as $row) {
                $counts[(string) $row->t] = $row->n;
            }
        } catch (\Throwable $e) {
            // Row estimates are optional.
        }

        $tableRows = [];
        foreach ($tables as $table) {
            $columns = [];
            $pk = [];

            try {
                $cols = DB::select('SHOW FULL COLUMNS FROM `'.$table.'`');
            } catch (\Throwable $e) {
                $tableRows[] = [$table, (string) ($counts[$table] ?? '?'), '?', '(unreadable)'];
                continue;
            }

            foreach ($cols as $col) {
                if ((string) ($col->Key ?? '') === 'PRI') {
                    $pk[] = (string) $col->Field;
                }
                $columns[] = (string) $col->Field.' ('.(string) ($col->Type ?? '?').')';
            }

            $columnSummary = count($columns) > 8
                ? implode(', ', array_slice($columns, 0, 8)).' +'.(count($columns) - 8).' more'
                : implode(', ', $columns);

            $tableRows[] = [
                $table,
                (string) ($counts[$table] ?? '?'),
                $pk === [] ? '-' : implode(',', $pk),
                $columnSummary,
            ];
        }

        $this->table(['Table', 'Rows (approx)', 'Primary key', 'Columns'], $tableRows);
        $this->newLine();

        // ------------------------------------------------------------------
        // 5. Sample rows from the resolved table
        // ------------------------------------------------------------------
        if ($mapping !== null) {
            $samples = max(0, (int) $this->option('samples'));

            if ($samples > 0) {
                $this->line('Sample rows from `'.$mapping['table'].'`:');

                try {
                    $rows = DB::table($mapping['table'])
                        ->select(
                            DB::raw('`'.$mapping['id'].'`'),
                            DB::raw('`'.$mapping['title'].'`'),
                            DB::raw('`'.$mapping['content'].'`')
                        )
                        ->limit($samples)
                        ->get();

                    $sampleRows = [];
                    foreach ($rows as $row) {
                        $vars = get_object_vars($row);
                        $content = (string) ($vars[$mapping['content']] ?? '');
                        $collapsed = preg_replace('/\s+/u', ' ', $content);
                        $sampleRows[] = [
                            (string) ($vars[$mapping['id']] ?? ''),
                            mb_substr((string) ($vars[$mapping['title']] ?? ''), 0, 40),
                            mb_substr(is_string($collapsed) ? $collapsed : $content, 0, 80),
                        ];
                    }

                    $this->table(['ID ('.$mapping['id'].')', 'Title ('.$mapping['title'].')', 'Text ('.$mapping['content'].')'], $sampleRows);
                } catch (\Throwable $e) {
                    $this->warn('Could not fetch sample rows: '.$e->getMessage());
                }
                $this->newLine();
            }

            // --------------------------------------------------------------
            // 6. Write-back availability + suggested ALTER (printed only)
            // --------------------------------------------------------------
            $statusCol = (string) config('narration.writeback.status_column', 'validation_status');
            $audioCol = (string) config('narration.writeback.audio_column', 'audio_file');

            $hasStatus = Schema::hasColumn($mapping['table'], $statusCol);
            $hasAudio = Schema::hasColumn($mapping['table'], $audioCol);

            $this->line('Write-back of the validation status onto `'.$mapping['table'].'`: '
                .(config('narration.writeback.enabled') ? 'enabled' : 'disabled').' in config');

            if ($hasStatus && $hasAudio) {
                $this->info("Both columns exist (`{$statusCol}`, `{$audioCol}`) - write-back is active.");
            } else {
                $this->warn('Missing columns on `'.$mapping['table'].'`: '
                    .($hasStatus ? '' : '`'.$statusCol.'` ')
                    .($hasAudio ? '' : '`'.$audioCol.'`')
                    .' - write-back will be skipped until they exist.');
                $this->line('Optionally run this yourself (the app never runs DDL):');
                $this->newLine();
                $this->line('  ALTER TABLE `'.$mapping['table'].'`');
                $add = [];
                if (! $hasStatus) {
                    $add[] = '    ADD COLUMN `'.$statusCol.'` VARCHAR(32) NULL';
                }
                if (! $hasAudio) {
                    $add[] = '    ADD COLUMN `'.$audioCol.'` VARCHAR(512) NULL';
                }
                $this->line(implode(",\n", $add).';');
            }
            $this->newLine();
        }

        // ------------------------------------------------------------------
        // 7. App table status
        // ------------------------------------------------------------------
        if (Schema::hasTable('narration_validations')) {
            try {
                $count = (int) DB::table('narration_validations')->count();
                $this->info('App table narration_validations exists ('.$count.' records).');
            } catch (\Throwable $e) {
                $this->info('App table narration_validations exists.');
            }
        } else {
            $this->warn('App table narration_validations is missing - run `php artisan migrate` once.');
        }

        $this->newLine();
        $this->info('Done. Nothing was modified.');

        return Command::SUCCESS;
    }
}
