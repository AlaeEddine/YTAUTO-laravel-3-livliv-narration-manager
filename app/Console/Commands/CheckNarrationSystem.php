<?php

namespace App\Console\Commands;

use App\Models\NarrationValidation;
use App\Services\LivlivAssets;
use App\Services\NarrationRepository;
use App\Services\TtsManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * System doctor: verifies every moving part of the Definition of Done
 * before you open the browser - MySQL access and mapping, TTS engines
 * (Realistic-Air for French, Habibi MAR for darija), the Livliv player
 * checkout and its dist/ build, and audio storage.
 */
class CheckNarrationSystem extends Command
{
    protected $signature = 'narration:check';

    protected $description = 'Check MySQL, TTS engines (Realistic-Air, Habibi MAR), Livliv player assets and storage; prints status and hints.';

    public function handle(
        TtsManager $tts,
        LivlivAssets $livliv,
        NarrationRepository $narrations,
    ): int {
        $this->info('Livliv Narration Manager - system check');
        $this->newLine();

        $failures = 0;

        // ------------------------------------------------------------------
        // PHP
        // ------------------------------------------------------------------
        $extensions = ['pdo_mysql', 'mbstring', 'openssl', 'fileinfo', 'curl'];
        $missing = [];
        foreach ($extensions as $extension) {
            if (! extension_loaded($extension)) {
                $missing[] = $extension;
            }
        }
        if ($missing === []) {
            $this->info('[PASS] PHP '.PHP_VERSION.' with required extensions.');
        } else {
            $this->warn('[HINT] PHP extensions not loaded: '.implode(', ', $missing)
                .' - install/enable them (needed by Laravel / the HTTP client).');
            $failures++;
        }

        // ------------------------------------------------------------------
        // MySQL + narration mapping
        // ------------------------------------------------------------------
        try {
            DB::select('SELECT 1');
            $this->info('[PASS] MySQL connection ('.(string) config('database.default').').');

            $mapping = $narrations->resolveMapping();
            if ($mapping !== null) {
                $this->info('[PASS] Narration mapping: table `'.$mapping['table'].'` '
                    .'(id: '.$mapping['id'].', title: '.$mapping['title'].', text: '.$mapping['content'].')'
                    .($mapping['source'] === 'auto' ? ' [auto-detected - pin in .env]' : ''));
            } else {
                $this->warn('[HINT] No narration table detected. Run `php artisan narration:inspect` '
                    .'and set NARRATION_TABLE / NARRATION_COLUMN_* in .env.');
                $failures++;
            }

            if (Schema::hasTable('narration_validations')) {
                try {
                    $count = (int) NarrationValidation::query()->count();
                    $this->info("[PASS] Table narration_validations exists ({$count} records).");
                } catch (\Throwable $e) {
                    $this->info('[PASS] Table narration_validations exists.');
                }
            } else {
                $this->warn('[HINT] Table narration_validations missing - run `php artisan migrate`.');
                $failures++;
            }
        } catch (\Throwable $e) {
            $this->error('[FAIL] MySQL connection failed: '.$e->getMessage());
            $failures++;
        }
        $this->newLine();

        // ------------------------------------------------------------------
        // TTS engines (Realistic-Air FR, Habibi MAR AR)
        // ------------------------------------------------------------------
        $this->line('TTS engines (production: Realistic-Air "'.config('tts.realisticair.voice_fr', 'francais1').'" FR, Habibi MAR "'.config('tts.habibi.voice_ar', 'arab1_ref').'" AR):');

        foreach ($tts->health() as $engine) {
            if ($engine['ok']) {
                $this->info('[PASS] '.$engine['id'].': '.$engine['message']);
            } else {
                $this->error('[FAIL] '.$engine['id'].': '.$engine['message']);
                $failures++;
            }
        }

        $this->info('[INFO] Reference voices installed: '.implode(', ', $tts->voices()));

        $this->newLine();

        // ------------------------------------------------------------------
        // Livliv player
        // ------------------------------------------------------------------
        $player = $livliv->playerPath();

        if ($player === null) {
            $this->error('[FAIL] Livliv player checkout not found.');
            $this->line('       Looked for: '.(string) config('livliv.player_path')
                .' (and fallbacks). Set LIVLIV_PLAYER_PATH in .env.');
            $failures++;
        } else {
            $this->info('[PASS] Livliv player checkout: '.$player);

            if ($livliv->isBuilt()) {
                $this->info('[PASS] dist/ build present (dist/index.js, dist/voice.js).');
            } else {
                $this->warn('[HINT] dist/ build missing - run once: cd '.$player.' && npm ci && npm run build');
                $failures++;
            }

            $characters = $livliv->characters();
            if ($characters === []) {
                $this->warn('[HINT] No characters found in '.$player.'/characters/.');
                $failures++;
            } else {
                $ids = array_column($characters, 'id');
                $this->info('[PASS] '.count($characters).' characters: '.implode(', ', array_slice($ids, 0, 12))
                    .(count($ids) > 12 ? ' +'.(count($ids) - 12).' more' : ''));
            }
        }
        $this->newLine();

        // ------------------------------------------------------------------
        // Storage
        // ------------------------------------------------------------------
        $audioDir = storage_path('app/public/audio');

        if (! is_dir($audioDir)) {
            @mkdir($audioDir, 0775, true);
        }

        if (is_dir($audioDir) && is_writable($audioDir)) {
            $this->info('[PASS] Audio storage writable: '.$audioDir);
        } else {
            $this->error('[FAIL] Audio storage not writable: '.$audioDir);
            $failures++;
        }

        $this->newLine();

        if ($failures === 0) {
            $this->info('All checks passed. Start the app with `php artisan serve` and open '
                .rtrim((string) config('app.url'), '/').'/');

            return Command::SUCCESS;
        }

        $this->warn("{$failures} item(s) need attention (FAIL/HINT above).");

        return Command::SUCCESS;
    }
}
