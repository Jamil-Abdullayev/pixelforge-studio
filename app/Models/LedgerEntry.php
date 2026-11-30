<?php

namespace App\Models;

use App\Enums\LedgerEntryType;
use Illuminate\Database\Eloquent\Model;

/**
 * One movement of credits on a user's account. The balance is the sum of the entries.
 *
 * @property int $user_id
 * @property LedgerEntryType $type
 * @property int $amount
 * @property string|null $generation_id
 */
class LedgerEntry extends Model
{
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => LedgerEntryType::class,
            'amount' => 'integer',
        ];
    }
}
