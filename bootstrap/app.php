<?php

use App\Domain\Exceptions\AccountNotFoundException;
use App\Domain\Exceptions\InsufficientFundsException;
use App\Domain\Exceptions\InvalidAmountException;
use App\Domain\Exceptions\SelfTransferException;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Routing\Middleware\ThrottleRequests;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: '',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // SEC-5: throttle the api group (limiter defined in AppServiceProvider::boot()).
        $middleware->api(prepend: [
            ThrottleRequests::class.':api',
        ]);

        // SEC-6: additive security headers on every response.
        $middleware->append(SecurityHeaders::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Pure JSON API mounted at root: always render errors as JSON
        // (e.g. validation failures → 422) rather than redirecting back.
        $exceptions->shouldRenderJsonWhen(fn () => true);

        $exceptions->render(
            fn (AccountNotFoundException $e) => response('0', 404)               // spec: 404 0
        );

        $exceptions->render(
            fn (InsufficientFundsException $e) => response()->json(['error' => 'insufficient funds'], 422)
        );

        $exceptions->render(
            fn (InvalidAmountException $e) => response()->json(['error' => 'invalid amount'], 422)
        );

        $exceptions->render(
            fn (SelfTransferException $e) => response()->json(['error' => 'self transfer'], 422)
        );
    })->create();
