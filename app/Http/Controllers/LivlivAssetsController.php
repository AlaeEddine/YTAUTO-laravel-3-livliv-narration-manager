<?php

namespace App\Http\Controllers;

use App\Services\LivlivAssets;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class LivlivAssetsController
{
    public function __construct(private readonly LivlivAssets $assets) {}

    /**
     * GET /api/characters - scanned from the existing player checkout.
     */
    public function characters(): JsonResponse
    {
        return response()->json(['characters' => $this->assets->characters()]);
    }

    /**
     * GET /api/characters/refresh - clear the scan cache and rescan.
     */
    public function refresh(): JsonResponse
    {
        $this->assets->refreshCharacters();

        return response()->json(['characters' => $this->assets->characters()]);
    }

    /**
     * GET /livliv/dist/{path} - the player's ESM build (dist/index.js,
     * dist/voice.js and whatever chunks vite emitted), served read-only.
     */
    public function dist(string $path): Response
    {
        return $this->assets->fileResponse('dist', $path);
    }

    /**
     * GET /livliv/characters/{path} - character packages: model.json,
     * textures/*.webp, cover.webp, *.livliv.
     */
    public function characterFile(string $path): Response
    {
        return $this->assets->fileResponse('characters', $path);
    }
}
