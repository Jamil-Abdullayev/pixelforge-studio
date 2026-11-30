<?php

namespace App\Http\Controllers;

use App\Billing\Money;
use App\Billing\Wallet;
use App\Enums\LedgerEntryType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CreditController extends Controller
{
    /**
     * "Buy" a pack of credits. No payment is taken: this stands in for a checkout.
     */
    public function store(Request $request, Wallet $wallet): RedirectResponse
    {
        $validated = $request->validate([
            'dollars' => ['required', 'integer', Rule::in(config('billing.credit_packs'))],
        ]);

        $wallet->credit($request->user(), Money::fromDollars((int) $validated['dollars']), LedgerEntryType::Purchase);

        return back();
    }
}
