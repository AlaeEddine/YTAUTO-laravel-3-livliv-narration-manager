<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$sd = app(App\Services\SoundDesign::class);
$video = storage_path('app/public/video/qa_job22_final.mp4');
$voice = storage_path('app/public/audio/narration_job_22_20261115_104122_r9ej.wav');
$out = storage_path('app/public/video/test_sound_job22.mp4');
$ok = $sd->mix($video, $voice, $out, $sd->defaultCues(33.2, 24.3));
echo ($ok ? 'ok' : 'FAILED')."\n";
echo implode("\n", array_slice($sd->lastOutput, -12))."\n";
