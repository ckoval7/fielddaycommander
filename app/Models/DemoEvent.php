<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Models;

use App\Services\DemoAnalyticsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DemoEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'demo_session_id',
        'type',
        'name',
        'route_name',
        'metadata',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function demoSession(): BelongsTo
    {
        return $this->belongsTo(DemoSession::class);
    }

    /**
     * Page views of pages a visitor actually opened, leaving out Livewire
     * updates and unnamed routes such as Echo's channel sign-ins.
     *
     * @param  Builder<self>  $query
     */
    public function scopeRealPageViews(Builder $query): void
    {
        $query->where('type', 'page_view')
            ->where(fn (Builder $q) => $q->whereNull('route_name')
                ->orWhere(fn (Builder $named) => $named
                    ->whereNotIn('route_name', DemoAnalyticsService::PLUMBING_ROUTES)
                    ->where('route_name', 'not like', DemoAnalyticsService::GENERATED_ROUTE_PREFIX.'%')));
    }

    /**
     * Events that show a visitor doing something: real page views, actions
     * and time-on-page beacons.
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisitorActivity(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->where('type', '!=', 'page_view')
            ->orWhere(fn (Builder $views) => $views->realPageViews()));
    }

    protected static function booted(): void
    {
        static::creating(function (self $event) {
            $event->created_at ??= now();
        });
    }

    /**
     * Analytics always live on the main database, never the per-visitor
     * demo connection that DemoMiddleware swaps in.
     */
    public function getConnectionName(): ?string
    {
        return $this->connection ?? config('demo.analytics_connection');
    }
}
