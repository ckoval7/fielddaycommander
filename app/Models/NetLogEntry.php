<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Models;

use App\Enums\NetPriority;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One exchange on a directed net: who called whom, when, and what was said.
 *
 * Unlike a Contact there is no exchange, scoring or duplicate check; the same
 * positions talk to each other all event. The FCC callsigns are a snapshot of
 * who was operating each tactical position when the entry was logged.
 */
class NetLogEntry extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'event_configuration_id',
        'net_id',
        'user_id',
        'logged_at',
        'from_station',
        'to_station',
        'from_callsign',
        'to_callsign',
        'message',
        'priority',
    ];

    protected function casts(): array
    {
        return [
            'logged_at' => 'datetime',
            'priority' => NetPriority::class,
        ];
    }

    public function eventConfiguration(): BelongsTo
    {
        return $this->belongsTo(EventConfiguration::class);
    }

    public function net(): BelongsTo
    {
        return $this->belongsTo(Net::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @param  Builder<NetLogEntry>  $query
     * @return Builder<NetLogEntry>
     */
    public function scopeForEvent(Builder $query, int $eventConfigurationId): Builder
    {
        return $query->where('event_configuration_id', $eventConfigurationId);
    }

    /**
     * The entry as a net log line, "[to] [from] [message]", with its
     * priority word when it isn't routine. Recalling an entry puts this in
     * the input for editing.
     */
    public function exchangeLine(): string
    {
        $priority = $this->priority === NetPriority::Routine ? '' : strtoupper($this->priority->value);

        return trim(implode(' ', array_filter([$this->to_station, $this->from_station, $priority, $this->message], fn ($part) => $part !== null && $part !== '')));
    }

    public function fromLabel(): string
    {
        return self::displayStation($this->from_station, $this->from_callsign);
    }

    public function toLabel(): string
    {
        return self::displayStation($this->to_station, $this->to_callsign);
    }

    /**
     * A station as the log shows it: the tactical name, with the licensed
     * operator's callsign when it differs, e.g. "Aid 7 (W1ABC)".
     */
    public static function displayStation(?string $station, ?string $callsign): string
    {
        if ($station === null || $station === '') {
            return $callsign ?? '';
        }

        if ($callsign === null || $callsign === '' || strcasecmp($station, $callsign) === 0) {
            return $station;
        }

        return "{$station} ({$callsign})";
    }
}
