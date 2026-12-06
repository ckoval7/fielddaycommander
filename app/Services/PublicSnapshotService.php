<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Models\Event;
use App\Models\Setting;
use Illuminate\Support\Facades\Storage;

/**
 * A copy of the public page's unchanging parts as one self-contained HTML
 * file: the site branding, the event's name, dates and location, talk-in and
 * visitor details, and a note that the club is on the air at its operating
 * site. Hosting shows it while a club runs its event on its own server.
 *
 * The file has its CSS and logo inline, and no scripts, forms or anything
 * else that makes a request, so it works when served from anywhere.
 */
class PublicSnapshotService
{
    /**
     * Where hosting puts live results later. Appears exactly once.
     */
    public const string LIVE_STATS_MARKER = '<!-- fdc:live-stats -->';

    /**
     * The largest the whole file may be.
     */
    public const int MAX_BYTES = 2 * 1024 * 1024;

    /**
     * The largest logo that is inlined. A bigger one is left out.
     */
    private const int MAX_LOGO_BYTES = 1024 * 1024;

    /**
     * @var array<string, string>
     */
    private const array IMAGE_TYPES = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'svg' => 'image/svg+xml',
    ];

    public function render(): string
    {
        $event = app(ActiveEventService::class)->getActiveEvent()
            ?? Event::query()->notEnded()->orderBy('start_time')->with('eventConfiguration')->first();

        $config = $event?->eventConfiguration;
        $siteName = Setting::get('site_name');
        $title = $siteName ?: ($config?->callsign ?? config('app.name'));
        $logo = $this->logoDataUri(Setting::get('site_logo_path'), $config?->logo_path);

        $html = view('public-snapshot', [
            'title' => $title,
            'eventName' => $event?->siteDisplayName(),
            'siteCallsigns' => $this->siteCallsigns($event),
            'tagline' => Setting::get('site_tagline') ?: ($config?->tagline ?? config('branding.default_tagline')),
            'welcome' => Setting::get('site_welcome_message'),
            'event' => $event,
            'config' => $config,
            'timezone' => (string) Setting::get('timezone', 'America/New_York'),
            'logo' => $logo,
            'marker' => self::LIVE_STATS_MARKER,
        ])->render();

        // A big logo is the only thing that can push the page over the limit.
        if (strlen($html) > self::MAX_BYTES && $logo !== null) {
            return str_replace($logo, '', $html);
        }

        return $html;
    }

    /**
     * Every callsign at the event's site when other events are linked to it,
     * primary first, or an empty list.
     *
     * @return list<string>
     */
    private function siteCallsigns(?Event $event): array
    {
        if ($event === null || ! $event->hasSiteSiblings()) {
            return [];
        }

        return $event->siblingEvents()
            ->map(fn (Event $sibling): ?string => $sibling->eventConfiguration?->callsign)
            ->filter()
            ->values()
            ->all();
    }

    /**
     * The logo the public page shows, as a data: URI, or null for none.
     */
    private function logoDataUri(?string $siteLogoPath, ?string $eventLogoPath): ?string
    {
        $file = match (true) {
            $siteLogoPath && Storage::disk('public')->exists($siteLogoPath) => Storage::disk('public')->path($siteLogoPath),
            (bool) $eventLogoPath => public_path(ltrim((string) $eventLogoPath, '/')),
            default => public_path(ltrim((string) config('branding.default_logo', '/images/logo.png'), '/')),
        };

        $type = self::IMAGE_TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? null;

        if ($type === null || ! is_file($file) || filesize($file) > self::MAX_LOGO_BYTES) {
            return null;
        }

        return "data:{$type};base64,".base64_encode((string) file_get_contents($file));
    }
}
