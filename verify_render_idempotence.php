<?php
declare(strict_types=1);

require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Jobs\RenderNarrationVideoJob;
use App\Models\NarrationJob;
use App\Services\HyperFramesRenderer;
use App\Services\VideoRenderer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

$model = NarrationJob::where('video_status', NarrationJob::VIDEO_COMPLETED)
    ->whereNotNull('video_path')
    ->get()
    ->first(fn (NarrationJob $row): bool => Storage::disk('public')->exists((string) $row->video_path));

if ($model === null) {
    fwrite(STDERR, "AUCUNE VIDEO DE REFERENCE SUR LE DISQUE\n");
    exit(2);
}

$fake = new class(app(HyperFramesRenderer::class)) extends VideoRenderer
{
    public bool $called = false;

    public function render(int $jobId, string $signedUrl, string $outputPath, string $audioPath = '', array $options = [], ?NarrationJob $job = null): array
    {
        $this->called = true;

        throw new RuntimeException('Le renderer a ete appele sur une video deja validee.');
    }
};

DB::beginTransaction();

try {
    $temp = NarrationJob::create([
        'source_ref' => 'qa_idempotence_'.bin2hex(random_bytes(6)),
        'title' => 'Verification idempotence rendu',
        'text' => 'Verification idempotence rendu.',
        'language' => 'fr-FR',
        'status' => NarrationJob::STATUS_COMPLETED,
        'audio_path' => (string) $model->audio_path,
        'video_status' => NarrationJob::VIDEO_COMPLETED,
        'video_path' => (string) $model->video_path,
    ]);

    (new RenderNarrationVideoJob($temp->id))->handle($fake);

    if ($fake->called) {
        throw new RuntimeException('REGRESSION : le rendu a ete relance.');
    }

    $after = $temp->fresh();

    if ($after->video_status !== NarrationJob::VIDEO_COMPLETED) {
        throw new RuntimeException('REGRESSION : statut video modifie.');
    }

    echo "PASS : rendu deja valide ignore, aucun appel renderer, statut inchange.\n";
} finally {
    DB::rollBack();
}
