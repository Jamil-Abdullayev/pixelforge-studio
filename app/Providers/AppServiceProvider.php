<?php

namespace App\Providers;

use App\Billing\Money;
use App\Billing\Wallet;
use App\Enums\LedgerEntryType;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Lazy loading and silently discarded attributes throw outside production.
        Model::shouldBeStrict(! $this->app->isProduction());

        Gate::define('view-admin-report', fn (User $user): bool => $user->is_admin);

        // Every new account starts with a little credit, so it can generate straight away.
        Event::listen(function (Registered $event): void {
            if ($event->user instanceof User) {
                app(Wallet::class)->credit(
                    $event->user,
                    Money::fromDollars((int) config('billing.welcome_credit_dollars')),
                    LedgerEntryType::WelcomeCredit,
                );
            }
        });
    }
}
