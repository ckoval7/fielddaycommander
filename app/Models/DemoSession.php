<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class DemoSession extends Model
{
    /**
     * Session key holding the site that sent the visitor, from the time they
     * reach the landing page until they start a sandbox.
     */
    public const string REFERRER_KEY = 'demo_referrer';

    protected $fillable = [
        'session_uuid',
        'role',
        'event_type',
        'invite_token',
        'participant_count',
        'host_user_id',
        'visitor_hash',
        'user_agent',
        'device_type',
        'referrer',
        'ip_country',
        'provisioned_at',
        'last_seen_at',
        'total_page_views',
        'total_actions',
        'was_reset',
        'expires_at',
    ];

    protected $attributes = [
        'total_page_views' => 0,
        'total_actions' => 0,
        'participant_count' => 1,
        'was_reset' => false,
    ];

    protected function casts(): array
    {
        return [
            'provisioned_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'expires_at' => 'datetime',
            'was_reset' => 'boolean',
            'total_page_views' => 'integer',
            'total_actions' => 'integer',
            'participant_count' => 'integer',
            'host_user_id' => 'integer',
        ];
    }

    private ?int $pageViewCountCache = null;

    private ?string $lastActiveAtCache = null;

    public function getVisitorIdAttribute(): string
    {
        return substr($this->visitor_hash, 0, 8);
    }

    public function events(): HasMany
    {
        return $this->hasMany(DemoEvent::class)->orderBy('id');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(DemoParticipant::class)->orderBy('id');
    }

    /**
     * Load each session's real page views and last activity in the same query,
     * so reports don't count Echo sign-ins or idle tabs.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWithActivity(Builder $query): void
    {
        $query->withCount(['events as page_view_count' => fn (Builder $q) => $q->realPageViews()])
            ->withMax(['events as last_active_at' => fn (Builder $q) => $q->visitorActivity()], 'created_at');
    }

    /**
     * Leave out sessions from the owner's own visitors: any visitor id in
     * demo.analytics_excluded_visitors, and every session from an address
     * that ever signed in with a call sign in demo.analytics_excluded_call_signs.
     *
     * @param  Builder<self>  $query
     */
    public function scopeExcludingOwnTraffic(Builder $query): void
    {
        foreach ((array) config('demo.analytics_excluded_visitors', []) as $visitorId) {
            $query->where('visitor_hash', 'not like', strtolower($visitorId).'%');
        }

        $callSigns = array_map(strtoupper(...), (array) config('demo.analytics_excluded_call_signs', []));

        if ($callSigns !== []) {
            $query->whereNotIn('visitor_hash', self::query()
                ->select('visitor_hash')
                ->whereHas('participants', fn (Builder $q) => $q->whereIn('call_sign', $callSigns)));
        }
    }

    /**
     * Pages the visitor opened, not counting Livewire updates or Echo sign-ins.
     */
    public function pageViewCount(): int
    {
        if (array_key_exists('page_view_count', $this->getAttributes())) {
            return (int) $this->getAttributes()['page_view_count'];
        }

        return $this->pageViewCountCache ??= $this->events()->realPageViews()->count();
    }

    /**
     * When the visitor last opened a page, did something or left a page.
     * Unlike last_seen_at, an idle tab's Echo reconnects don't move it.
     */
    public function lastActiveAt(): Carbon
    {
        if (array_key_exists('last_active_at', $this->getAttributes())) {
            $value = $this->getAttributes()['last_active_at'];
        } else {
            $value = $this->lastActiveAtCache ??= $this->events()->visitorActivity()->max('created_at');
        }

        if ($value === null) {
            return $this->provisioned_at;
        }

        $active = $this->asDateTime($value);

        return $active->greaterThan($this->provisioned_at) ? $active : $this->provisioned_at;
    }

    /**
     * The page on another site that sent the visitor here, without its query
     * string. Null for direct visits and for the demo's own pages.
     */
    public static function externalReferrer(Request $request): ?string
    {
        $parts = parse_url((string) $request->headers->get('referer'));

        if (! is_array($parts)
            || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https', 'android-app'], true)
            || blank($parts['host'] ?? null)
            || strcasecmp($parts['host'], $request->getHost()) === 0) {
            return null;
        }

        return Str::limit(strtolower($parts['scheme'].'://'.$parts['host']).($parts['path'] ?? ''), 500, '');
    }

    /**
     * The visitor's country from Cloudflare's CF-IPCountry header, when the
     * demo sits behind Cloudflare. Unknown and Tor visitors get null.
     */
    public static function countryFromRequest(Request $request): ?string
    {
        $country = strtoupper((string) $request->header('CF-IPCountry'));

        return preg_match('/^[A-Z]{2}$/', $country) === 1 && ! in_array($country, ['XX', 'T1'], true)
            ? $country
            : null;
    }

    /**
     * Whether more people can join this sandbox with its invite link.
     */
    public static function invitesEnabled(): bool
    {
        return self::maxParticipants() > 1;
    }

    /**
     * The most people who may share one sandbox, including whoever provisioned it.
     */
    public static function maxParticipants(): int
    {
        return max(1, (int) config('demo.max_users_per_session', 5));
    }

    /**
     * The session's invite token, generating one the first time it is shared.
     */
    public function ensureInviteToken(): string
    {
        return $this->invite_token ?? $this->rotateInviteToken();
    }

    /**
     * Replace the invite token so links shared earlier stop working.
     */
    public function rotateInviteToken(): string
    {
        $this->update(['invite_token' => Str::random(48)]);

        return $this->invite_token;
    }

    /**
     * Whether the given account belongs to the visitor who provisioned the
     * sandbox. Sessions from before hosts were recorded count everyone as host.
     */
    public function isHostedBy(int $userId): bool
    {
        return $this->host_user_id === null || $this->host_user_id === $userId;
    }

    /**
     * Whether this visitor may drop the sandbox when they leave it: they
     * started it, nobody joined through an invite, and it is still live.
     */
    public function isDisposableBy(int $userId): bool
    {
        return $this->isHostedBy($userId)
            && $this->participant_count <= 1
            && ! $this->hasExpired();
    }

    /**
     * Mark a live sandbox expired, so invites stop and nobody else retires
     * it. The check and the update are one conditional UPDATE, so of two
     * requests retiring the same sandbox at once only one gets true.
     */
    public function retire(): bool
    {
        $retired = static::query()
            ->whereKey($this->getKey())
            ->where('expires_at', '>', now())
            ->update(['expires_at' => now()]) > 0;

        $this->refresh();

        return $retired;
    }

    public function hasExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isFull(): bool
    {
        return $this->participant_count >= self::maxParticipants();
    }

    /**
     * Admit one more person through the invite link.
     *
     * Seats are never given back: the limit caps how many people a link can
     * ever let in, so a widely shared link cannot fill the sandbox again once
     * earlier guests drift away. The check and the increment happen in one
     * conditional UPDATE so two people joining at once cannot exceed it.
     */
    public function claimSeat(): bool
    {
        $claimed = static::query()
            ->whereKey($this->getKey())
            ->where('participant_count', '<', self::maxParticipants())
            ->increment('participant_count') > 0;

        $this->refresh();

        return $claimed;
    }

    public static function parseDeviceType(string $userAgent): string
    {
        if (preg_match('/Mobile|Android.*Mobile|iPhone|iPod|BlackBerry|Opera Mini|IEMobile/i', $userAgent)) {
            return 'mobile';
        }

        if (preg_match('/iPad|Android(?!.*Mobile)|Tablet/i', $userAgent)) {
            return 'tablet';
        }

        return 'desktop';
    }

    public static function visitorHash(string $ip): string
    {
        return hash('sha256', $ip.config('app.key'));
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
