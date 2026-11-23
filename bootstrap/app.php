<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Retour OAuth Google sur l'URI racine (http://127.0.0.1:8000/?code=…)
        // — les URI http://127.0.0.1:8000/ et http://localhost:8000/ doivent
        // être déclarées EXACTEMENT (octet par octet, slash final compris)
        // dans la console Google Cloud de CHAQUE projet : voir
        // config/youtube.php et start-oauth-local.bat.
        $middleware->web(\App\Http\Middleware\HandleOAuthRootCallback::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
