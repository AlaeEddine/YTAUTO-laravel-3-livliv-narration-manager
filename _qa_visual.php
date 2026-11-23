<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$qa = app(App\Services\RenderQa::class);
$video = storage_path('app/public/video/narration_job_25_20261116_024651_sound.mp4');
$r = $qa->check($video, ['width' => 1920, 'height' => 1080, 'fps' => 60], 25);
echo 'qa passed: '.($r['passed'] ? 'yes' : 'no')."\n";
foreach ($r['checks'] as $k => $c) { echo '  '.($c['ok'] ? 'OK  ' : 'FAIL').' '.$k.': '.$c['detail']."\n"; }
