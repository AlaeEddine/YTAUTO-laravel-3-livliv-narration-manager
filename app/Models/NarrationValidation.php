<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row per audio generation / validation.
 *
 * Statuses:
 *   generated  - audio was produced by the local TTS engine (a draft, not yet confirmed)
 *   validated  - the user clicked Validate; this is the persisted result
 *
 * narration_key stores the primary key value of YOUR narration row (as a
 * string, because the existing table's key type is unknown), together with
 * narration_table as a snapshot of the mapping used at generation time.
 */
class NarrationValidation extends Model
{
    protected $fillable = [
        'narration_table',
        'narration_key',
        'title_snapshot',
        'text_snapshot',
        'avatar_id',
        'voice',
        'tts_endpoint',
        'audio_path',
        'status',
        'validated_at',
    ];

    protected function casts(): array
    {
        return [
            'validated_at' => 'datetime',
        ];
    }
}
