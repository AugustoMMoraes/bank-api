<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Bank;
use App\Domain\Repositories\AccountRepository;
use App\Infrastructure\Persistence\InMemoryAccountRepository;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One shared in-memory store behind the repository interface.
        $this->app->singleton(AccountRepository::class, InMemoryAccountRepository::class);

        // Bank is stateless (it delegates to the repository); bind it as a singleton
        // so the same object graph is reused.
        $this->app->singleton(Bank::class);
    }

    public function boot(): void
    {
        //
    }
}
