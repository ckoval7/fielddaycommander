<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Models;

use Database\Factories\WorldRadioLeagueConnectionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An event entry's link to a World Radio League account: the API key
 * (encrypted at rest), the account details WRL reported for it, and the
 * logbook contacts go to.
 */
class WorldRadioLeagueConnection extends Model
{
    /** @use HasFactory<WorldRadioLeagueConnectionFactory> */
    use HasFactory;

    protected $fillable = [
        'event_configuration_id',
        'api_key',
        'account',
        'logbook_id',
        'logbook_name',
        'live_sync_enabled',
        'checked_at',
        'paused_until',
        'last_error_code',
        'last_error_message',
        'last_synced_at',
    ];

    protected $hidden = ['api_key'];

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'account' => 'array',
            'live_sync_enabled' => 'boolean',
            'checked_at' => 'datetime',
            'paused_until' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    public function eventConfiguration(): BelongsTo
    {
        return $this->belongsTo(EventConfiguration::class);
    }

    /**
     * Whether WRL's rate limit asked us to wait and that wait isn't over.
     */
    public function isPaused(): bool
    {
        return $this->paused_until !== null && $this->paused_until->isFuture();
    }

    /**
     * Whether the account may use bulk ADIF import, as of the last check.
     */
    public function canBulkImport(): bool
    {
        return (int) data_get($this->account, 'limits.importContactsPerDay', 0) > 0;
    }

    /**
     * The last four characters of the key, for showing which key is saved.
     */
    public function keyHint(): string
    {
        return substr((string) $this->api_key, -4);
    }
}
