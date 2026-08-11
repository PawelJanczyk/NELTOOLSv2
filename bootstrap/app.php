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
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'admin' => \App\Http\Middleware\AdminAuth::class,
            'guest.admin' => \App\Http\Middleware\RedirectIfAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();

// Wycisza ostrzeżenia PHP 8.5 "Deprecated" (np. PDO::MYSQL_ATTR_SSL_CA), które
// zaśmiecają stronę lokalnie. Nie dotyczą serwera (PHP 8.2). Błędy i tak są logowane.
error_reporting(error_reporting() & ~E_DEPRECATED);
