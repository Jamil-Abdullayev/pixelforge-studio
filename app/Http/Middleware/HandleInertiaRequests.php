<?php

namespace App\Http\Middleware;

use App\Billing\Money;
use App\Billing\Wallet;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * @var string
     */
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user,
            ],
            // Lazy: only computed when a page (or a partial reload) asks for it.
            'wallet' => fn (): ?array => $user ? $this->wallet($user) : null,
            'credit_packs' => config('billing.credit_packs'),
        ];
    }

    /**
     * @return array{balance: string, held: string, available: string}
     */
    private function wallet(User $user): array
    {
        $wallet = app(Wallet::class);
        $balance = $wallet->balance($user);
        $held = $wallet->held($user);

        return [
            'balance' => Money::toDecimal($balance),
            'held' => Money::toDecimal($held),
            'available' => Money::toDecimal($balance - $held),
        ];
    }
}
