<?php

namespace App\Contracts;

interface TtsEngine
{
    /**
     * @return array{ok: bool, message: string, detail: mixed}
     */
    public function health(): array;

    /**
     * @return array{wav: string, voice: string, endpoint: string}
     */
    public function synthesize(string $text, ?string $voice = null): array;
}
