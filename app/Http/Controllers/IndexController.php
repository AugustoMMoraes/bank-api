<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

final class IndexController
{
    /**
     * API root: a small discovery document describing the available endpoints.
     */
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'name' => config('app.name'),
            'endpoints' => [
                'reset' => ['method' => 'POST', 'uri' => '/reset'],
                'event' => ['method' => 'POST', 'uri' => '/event'],
                'balance' => ['method' => 'GET', 'uri' => '/balance?account_id={id}'],
                'health' => ['method' => 'GET', 'uri' => '/up'],
            ],
        ]);
    }
}
