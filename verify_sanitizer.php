<?php
declare(strict_types=1);

require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\NarrationSanitizer;

$cases = [
    'Une offre de Chargé(e) de recrutement à Casablanca.' => 'Une offre de Chargé de recrutement à Casablanca.',
    'Nous cherchons un Chargé(e)s de mission et une Chargée confirmée.' => 'Nous cherchons un Chargé de mission et une Chargée confirmée.',
    'خذ وقتك، فأنا بجانبك دائما. Bonjour à tous.' => 'Bonjour à tous.',
];

$sanitizer = app(NarrationSanitizer::class);

foreach ($cases as $input => $expected) {
    $result = $sanitizer->clean($input, 'fr-FR');

    if ($result['text'] !== $expected) {
        fwrite(STDERR, 'ÉCHEC: '.json_encode($result, JSON_UNESCAPED_UNICODE).' attendu '.json_encode($expected, JSON_UNESCAPED_UNICODE)."\n");
        exit(1);
    }
}

// Le transcript lit `meta.sections` : chaque section doit être épurée aussi,
// sinon l'audio dit « Chargé » et le SRT dit « Chargé(e) ».
$sections = $sanitizer->cleanSections([
    'Une offre de Chargé(e) de recrutement à Casablanca.',
    'Deuxième paragraphe sans écriture inclusive.',
], 'fr-FR');

if ($sections['sections'][0] !== 'Une offre de Chargé de recrutement à Casablanca.'
    || $sections['sections'][1] !== 'Deuxième paragraphe sans écriture inclusive.'
    || $sections['removed'] !== ['écriture inclusive (e)']) {
    fwrite(STDERR, 'ÉCHEC sections: '.json_encode($sections, JSON_UNESCAPED_UNICODE)."\n");
    exit(1);
}

echo 'PASS : texte, sections et phrase parasite neutralisés (audio = sous-titres).'."\n";
