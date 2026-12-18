<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Models;

use Database\Factories\WorldRadioLeagueContactSyncFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where one contact stands with World Radio League live sync: the WRL
 * contact id once sent, when it was last sent, or why it can't be.
 */
class WorldRadioLeagueContactSync extends Model
{
    /** @use HasFactory<WorldRadioLeagueContactSyncFactory> */
    use HasFactory;

    /** WRL has no such band (above 23cm, or no frequency to place a satellite contact). */
    public const string SKIPPED_BAND = 'unsupported_band';

    /** WRL refused the contact as sent; it is retried once the contact changes. */
    public const string SKIPPED_REFUSED = 'refused';

    protected $fillable = [
        'contact_id',
        'event_configuration_id',
        'wrl_contact_id',
        'synced_at',
        'contact_updated_at',
        'skipped_reason',
        'error_code',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'synced_at' => 'datetime',
            'contact_updated_at' => 'datetime',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class)->withTrashed();
    }

    public function eventConfiguration(): BelongsTo
    {
        return $this->belongsTo(EventConfiguration::class);
    }
}
