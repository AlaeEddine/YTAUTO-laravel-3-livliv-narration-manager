<?php

declare(strict_types=1);

require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\YouTubePack;

$cases = [
    ['💼 Salaire 500k/an ! Offre emploi Casablanca', '500 000 dirhams par an', true],
    ['💼 Salaire 500 000 dirhams par an', '500 000 dirhams par an', false],
    ['💼 Salaire 500.000 dirhams', '500 000 dirhams par an', false],
    ['💼 Salaire 500,000 dirhams', '500 000 dirhams par an', false],
    ['🚀 وظيفة مساندة إدارة في مركز دانون', '5000 درهم', false],
];

foreach ($cases as [$hook, $salary, $expected]) {
    $actual = YouTubePack::hookAltersNumber($hook, $salary);

    if ($actual !== $expected) {
        fwrite(STDERR, 'ÉCHEC: '.json_encode(['hook' => $hook, 'salary' => $salary, 'attendu' => $expected, 'obtenu' => $actual], JSON_UNESCAPED_UNICODE)."\n");
        exit(1);
    }
}

echo 'PASS : un hook ne peut pas raccourcir un salaire groupé (500 000 / 500.000 / 500,000).'."\n";
