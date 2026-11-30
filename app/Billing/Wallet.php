<?php

namespace App\Billing;

use App\Enums\LedgerEntryType;
use App\Models\Generation;
use App\Models\User;

/**
 * A user's credits. Credits are US dollars, kept in nanodollars.
 *
 * The balance is never stored: it is the sum of the ledger entries, so it
 * cannot disagree with the history that produced it.
 */
class Wallet
{
    /**
     * Credits the user owns, including those reserved for running generations.
     */
    public function balance(User $user): int
    {
        return (int) $user->ledgerEntries()->sum('amount');
    }

    /**
     * Reserved for generations that have not finished: the most each could cost.
     */
    public function held(User $user): int
    {
        return (int) $user->generations()->active()->sum('maximum_charge');
    }

    /**
     * What the user can spend on a new generation right now.
     */
    public function available(User $user): int
    {
        return $this->balance($user) - $this->held($user);
    }

    public function credit(User $user, int $amount, LedgerEntryType $type): void
    {
        $user->ledgerEntries()->create(['type' => $type, 'amount' => $amount]);
    }

    /**
     * Charge the user for a finished generation.
     *
     * Called once, from the transaction that moves the generation to
     * "succeeded". The unique index on (generation_id, type) is the last line
     * of defence: a second charge for the same generation cannot be inserted.
     */
    public function chargeFor(Generation $generation): void
    {
        $generation->user->ledgerEntries()->create([
            'type' => LedgerEntryType::GenerationCharge,
            'amount' => -$generation->charge,
            'generation_id' => $generation->id,
        ]);
    }
}
