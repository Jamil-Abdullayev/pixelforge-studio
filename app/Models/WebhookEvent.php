<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A webhook event that has been received and handled. Kept to deduplicate redeliveries.
 */
class WebhookEvent extends Model
{
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
        ];
    }
}
