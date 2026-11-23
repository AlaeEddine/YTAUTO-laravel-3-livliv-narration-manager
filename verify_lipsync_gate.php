<?php

declare(strict_types=1);

/**
 * Non-regression check for the blocking lip-sync gate.
 *
 * RenderQa deliberately refuses a render whose mouth animation is not driven
 * by the audio. This script feeds the private lipsyncReport() three synthetic
 * traces and asserts the gate keeps its decision boundary:
 *   - correlated trace   -> passes every threshold
 *   - frame-clock trace  -> rejected (no mouth/voice correlation)
 *   - missing trace      -> null (renderer divergence, must fail)
 *   - `_sound` suffix    -> the base render's trace is still found
 *
 * Run: C:\xampp\php\php.exe verify_lipsync_gate.php
 */

require __DIR__.'/vendor/autoload.php';

$app = require __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\RenderQa;

$dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'lipsync_gate_'.bin2hex(random_bytes(6));
mkdir($dir, 0777, true);

$report = (new ReflectionMethod(RenderQa::class, 'lipsyncReport'));
$report->setAccessible(true);
$qa = new RenderQa();

$passes = static function (array $r): bool {
    return $r['samples'] >= 20
        && $r['correlation'] >= 0.45
        && $r['max'] >= 0.28
        && $r['quiet'] <= 0.35;
};

$failures = [];

try {
    // 1. Correlated trace: the mouth opens with the measured level.
    $good = [];
    for ($i = 0; $i < 200; $i++) {
        $speech = ($i % 40) < 26;
        $level = $speech ? round(0.3 + 0.7 * (0.5 + 0.5 * sin($i / 3)), 4) : 0.02;
        $good[] = [
            't' => round($i / 60, 3),
            'mouth' => round(0.12 + 0.6 * $level, 4),
            'level' => $level,
            'vowel' => round(0.5 + 0.5 * $level, 4),
        ];
    }
    file_put_contents($dir.'/good.lipsync.json', json_encode($good));
    $goodReport = $report->invoke($qa, $dir.'/good.mp4');

    if ($goodReport === null || ! $passes($goodReport)) {
        $failures[] = 'trace corrélée rejetée: '.json_encode($goodReport, JSON_UNESCAPED_UNICODE);
    } else {
        echo 'PASS trace corrélée : '.json_encode($goodReport)."\n";
    }

    // 2. Frame-clock trace: mouth follows time, not the voice.
    $bad = [];
    for ($i = 0; $i < 200; $i++) {
        $speech = ($i % 40) < 26;
        $bad[] = [
            't' => round($i / 60, 3),
            'mouth' => round(0.3 + 0.3 * sin($i / 5), 4),
            'level' => $speech ? round(0.3 + 0.7 * (0.5 + 0.5 * sin($i / 3)), 4) : 0.02,
            'vowel' => 0.5,
        ];
    }
    file_put_contents($dir.'/bad.lipsync.json', json_encode($bad));
    $badReport = $report->invoke($qa, $dir.'/bad.mp4');

    if ($badReport === null || $badReport['correlation'] >= 0.45) {
        $failures[] = 'trace « horloge » acceptée à tort: '.json_encode($badReport, JSON_UNESCAPED_UNICODE);
    } else {
        echo 'PASS trace horloge rejetée : '.json_encode($badReport)."\n";
    }

    // 3. Missing trace must be reported as missing, never as "pass".
    $missingReport = $report->invoke($qa, $dir.'/absent.mp4');

    if ($missingReport !== null) {
        $failures[] = 'trace absente non détectée: '.json_encode($missingReport, JSON_UNESCAPED_UNICODE);
    } else {
        echo "PASS trace absente signalée null\n";
    }

    // 4. The published `_sound` mux points back to the base render's trace.
    $soundReport = $report->invoke($qa, $dir.'/good_sound.mp4');

    if ($soundReport === null || ! $passes($soundReport)) {
        $failures[] = 'repli _sound échoué: '.json_encode($soundReport, JSON_UNESCAPED_UNICODE);
    } else {
        echo "PASS repli _sound : trace du rendu de base retrouvée\n";
    }
} finally {
    foreach (glob($dir.'/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($dir);
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'ÉCHEC: '.$failure."\n");
    }
    exit(1);
}

echo "PASS : le gate lip-sync distingue une vraie bouche animée d'un faux positif.\n";
