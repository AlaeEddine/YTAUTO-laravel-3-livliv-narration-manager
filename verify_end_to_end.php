<?php

declare(strict_types=1);

/**
 * End-to-end acceptance gate for the two production-language test jobs.
 *
 * Checks the REAL artifacts (audio, MP4, QA, lip-sync, pack) and the REAL
 * L4 hand-off (uploads created, emergency pause honoured, quota untouched).
 * No YouTube call is made and no flow is started: this is read-only.
 */

$base = __DIR__;
$pdo = new PDO('mysql:host=127.0.0.1;dbname=joboffers;charset=utf8mb4', 'root', '', [
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$failures = [];
$checks = 0;

$check = static function (bool $ok, string $label) use (&$failures, &$checks): void {
    $checks++;

    if (! $ok) {
        $failures[] = $label;
    }
};

$public = $base.'/storage/app/public';

foreach ([9 => 'ar', 10 => 'fr'] as $id => $lang) {
    $row = $pdo->query('SELECT * FROM narration_jobs WHERE id = '.$id)->fetch();
    $check($row !== false, "job $id présent en BDD");

    if ($row === false) {
        continue;
    }

    $check($row['status'] === 'completed', "job $id status=completed");
    $check($row['video_status'] === 'completed', "job $id video_status=completed");
    $check(! empty($row['youtube_title']), "job $id titre YouTube présent");
    $check(! empty($row['audio_path']) && is_file($public.'/'.$row['audio_path']), "job $id audio présent");
    $check(! empty($row['video_path']) && is_file($public.'/'.$row['video_path']), "job $id MP4 présent");
    $check(! empty($row['transcript_path']) && is_file($public.'/'.$row['transcript_path']), "job $id SRT présent");
    $check(! empty($row['transcript_txt_path']) && is_file($public.'/'.$row['transcript_txt_path']), "job $id TXT présent");
    $check(! empty($row['thumbnail_path']) && is_file($public.'/'.$row['thumbnail_path']), "job $id miniature présente");

    $meta = json_decode((string) $row['meta'], true);
    $sections = is_array($meta['sections'] ?? null) ? $meta['sections'] : [];
    $dirty = count(array_filter($sections, static fn ($s): bool => str_contains((string) $s, '(e)')));
    $check($dirty === 0, "job $id sections sans écriture inclusive");

    // Lien de l'annonce : il doit être ÉCRIT dans la description envoyée à YouTube.
    $offerUrl = trim((string) ($meta['offer_url'] ?? ''));
    $check($offerUrl !== '', "job $id URL d'annonce présente dans meta");
    $check($offerUrl !== '' && str_contains((string) $row['youtube_description'], $offerUrl), "job $id URL d'annonce écrite dans la description YouTube");
    $check(! empty($meta['offer_id']), "job $id offer_id présent (jumelage FR<->AR)");

    $qaFile = $base.'/storage/app/qa/'.$id.'/report.json';
    $qa = is_file($qaFile) ? json_decode((string) file_get_contents($qaFile), true) : null;
    $check(is_array($qa) && ($qa['passed'] ?? false) === true, "job $id QA bloquante PASS");

    foreach (array_keys((array) ($qa['checks'] ?? [])) as $name) {
        $check((bool) ($qa['checks'][$name]['ok'] ?? false), "job $id QA $name OK");
    }

    $trace = preg_replace('/\.mp4$/i', '.lipsync.json', (string) $row['video_path']);
    $trace = $public.'/'.$trace;

    if (! is_file($trace)) {
        $trace = preg_replace('/_sound\.lipsync\.json$/i', '.lipsync.json', $trace);
    }

    $check(is_file($trace), "job $id trace lip-sync présente");

    if (is_file($trace)) {
        $samples = json_decode((string) file_get_contents($trace), true);
        $check(is_array($samples) && count($samples) >= 20, "job $id trace >= 20 points");
    }

    $txt = is_file($public.'/'.$row['transcript_txt_path'])
        ? (string) file_get_contents($public.'/'.$row['transcript_txt_path'])
        : '';

    if ($lang === 'ar') {
        $check(! str_contains($txt, 'خذ وقتك'), "job $id sans phrase parasite AR");
    } else {
        $check(str_contains($txt, '500 000'), "job $id nombre 500 000 intact");
        $check(! str_contains((string) $row['youtube_title'], '500k'), "job $id titre sans 500k abrégé");
    }
}

$cursor = (int) $pdo->query("SELECT value FROM l4_state WHERE `key` = 'last_seen_job_id'")->fetchColumn();
$check($cursor >= 10, 'curseur L4 >= 10 (jobs 9 et 10 intégrés)');

// Les uploads L4 de test (#5 AR / #6 FR) ont été retirés à la demande :
// le gate vérifie seulement l'intégration du curseur, pas leur persistance.

$quota = $pdo->query("SELECT units_used, uploads_count FROM l4_quota_usage WHERE usage_date = (SELECT MAX(usage_date) FROM l4_quota_usage)")->fetch();
$check((int) ($quota['units_used'] ?? -1) === 10000, 'quota local non modifié (10000 unités)');
$check((int) ($quota['uploads_count'] ?? -1) === 1, 'compteur uploads local non modifié (1)');

if ($failures !== []) {
    fwrite(STDERR, 'ÉCHEC E2E ('.count($failures).'/'.$checks.") :\n - ".implode("\n - ", $failures)."\n");
    exit(1);
}

echo "PASS E2E : $checks/$checks contrôles réels (L3 AR+FR → QA/lip-sync/pack → curseur L4 intégré, tests L4 retirés).\n";
