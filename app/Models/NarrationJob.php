<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One narration requested through the machine API. Independent from the
 * manual UI flow (narration_validations): downstream services poll this
 * row's status and download the produced WAV.
 */
class NarrationJob extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_RENDERING = 'rendering';

    public const VIDEO_NONE = 'none';

    public const VIDEO_RENDERING = 'rendering';

    public const VIDEO_COMPLETED = 'completed';

    public const VIDEO_FAILED = 'failed';

    protected $fillable = [
        'source_ref',
        'title',
        'text',
        'language',
        'voice',
        'avatar',
        'meta',
        'status',
        'error',
        'audio_path',
        'audio_mime',
        'bytes',
        'video_status',
        'video_path',
        'video_mime',
        'video_bytes',
        'video_error',
        'video_rendered_at',
        'youtube_title',
        'youtube_description',
        'youtube_tags',
        'transcript_path',
        'transcript_txt_path',
        'thumbnail_path',
        'youtube_generated_at',
        'endpoint',
        'attempts',
        'queued_at',
        'started_at',
        'completed_at',
        'failed_at',
    ];

    protected function casts(): array
    {
        return [
            'bytes' => 'integer',
            'meta' => 'array',
            'youtube_tags' => 'array',
            'video_bytes' => 'integer',
            'attempts' => 'integer',
            'queued_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'failed_at' => 'datetime',
            'video_rendered_at' => 'datetime',
            'youtube_generated_at' => 'datetime',
        ];
    }

    public function audioUrl(): ?string
    {
        if ($this->audio_path === null || $this->audio_path === '') {
            return null;
        }

        return url('/media/audio/'.basename($this->audio_path));
    }

    public function videoUrl(): ?string
    {
        if ($this->video_path === null || $this->video_path === '') {
            return null;
        }

        return url('/media/video/'.basename($this->video_path));
    }

    public function thumbnailUrl(): ?string
    {
        if ($this->thumbnail_path === null || $this->thumbnail_path === '') {
            return null;
        }

        return url('/media/thumbnail/'.basename($this->thumbnail_path));
    }

    public function transcriptUrl(): ?string
    {
        if ($this->transcript_path === null || $this->transcript_path === '') {
            return null;
        }

        return url('/media/transcript/'.basename($this->transcript_path));
    }

    public function transcriptTxtUrl(): ?string
    {
        if ($this->transcript_txt_path === null || $this->transcript_txt_path === '') {
            return null;
        }

        return url('/media/transcript/'.basename($this->transcript_txt_path));
    }

    /** Stable JSON contract consumed by the orchestrator. */
    public function toApiPayload(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'error' => $this->error,
            'title' => $this->title,
            'language' => $this->language,
            'voice' => $this->voice,
            'avatar' => $this->avatar,
            'source_ref' => $this->source_ref,
            'meta' => $this->meta,
            'audio_url' => $this->audioUrl(),
            'audio_path' => $this->audio_path,
            'bytes' => $this->bytes,
            'video_status' => $this->video_status,
            'video_url' => $this->videoUrl(),
            'video_path' => $this->video_path,
            'video_mime' => $this->video_mime,
            'video_bytes' => $this->video_bytes,
            'video_error' => $this->video_error,
            'video_rendered_at' => $this->video_rendered_at?->toIso8601String(),
            'youtube' => [
                'title' => $this->youtube_title,
                'description' => $this->youtube_description,
                'tags' => $this->youtube_tags ?? [],
                'thumbnail_url' => $this->thumbnailUrl(),
                'thumbnail_path' => $this->thumbnail_path,
                'transcript_url' => $this->transcriptUrl(),
                'transcript_txt_url' => $this->transcriptTxtUrl(),
                'transcript_path' => $this->transcript_path,
                'generated_at' => $this->youtube_generated_at?->toIso8601String(),
                'offer_url' => $this->meta['offer_url'] ?? null,
            ],
            'queued_at' => $this->queued_at?->toIso8601String(),
            'started_at' => $this->started_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'failed_at' => $this->failed_at?->toIso8601String(),
        ];
    }
}
