<?php

use App\Http\Middleware\NarrationApiKey;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Machine-to-machine calls carry no CSRF token.
        $middleware->validateCsrfTokens(except: [
            'api/jobs',
            'api/jobs/*',
        ]);

        $middleware->alias([
            'narration.api' => NarrationApiKey::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
