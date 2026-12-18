<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Models;

use Database\Factories\WorldRadioLeagueUploadFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One bulk ADIF upload of an event's log to World Radio League. The status
 * is WRL's own import status, plus "preparing" before WRL has an import.
 */
class WorldRadioLeagueUpload extends Model
{
    /** @use HasFactory<WorldRadioLeagueUploadFactory> */
    use HasFactory;

    public const string STATUS_PREPARING = 'preparing';

    /** Statuses after which WRL does nothing more with the import. */
    public const array FINISHED_STATUSES = [
        'complete',
        'complete_with_errors',
        'failed',
        'rejected',
        'expired',
        'cancelled',
    ];

    protected $fillable = [
        'event_configuration_id',
        'user_id',
        'import_id',
        'status',
        'contact_count',
        'skipped_count',
        'counts',
        'error_code',
        'error_message',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'counts' => 'array',
            'contact_count' => 'integer',
            'skipped_count' => 'integer',
            'finished_at' => 'datetime',
        ];
    }

    public function eventConfiguration(): BelongsTo
    {
        return $this->belongsTo(EventConfiguration::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isFinished(): bool
    {
        return in_array($this->status, self::FINISHED_STATUSES, true);
    }

    public function succeeded(): bool
    {
        return in_array($this->status, ['complete', 'complete_with_errors'], true);
    }

    /**
     * What is happening to an unfinished upload, in WRL's own stages: ours
     * (preparing), then awaiting_upload, uploaded, queued and processing.
     */
    public function stageDescription(): string
    {
        return match ($this->status) {
            self::STATUS_PREPARING => 'Preparing the ADIF file',
            'awaiting_upload' => 'Sending the file to World Radio League',
            'uploaded' => 'File sent to World Radio League',
            'queued' => 'Your log is in World Radio League\'s import queue',
            'processing' => 'World Radio League is importing your log',
            default => 'Waiting for World Radio League',
        };
    }
}
