<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Support;

use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Lets the app sit behind Cloudflare's proxy.
 *
 * TRUSTED_PROXIES accepts the keyword `cloudflare`, which stands for
 * Cloudflare's published edge ranges, so the real visitor address in
 * X-Forwarded-For reaches login limits and the audit log. The list is
 * bundled because the server may have no internet to fetch it; refresh it
 * from https://www.cloudflare.com/ips-v4 and /ips-v6.
 *
 * HTML pages are also kept out of Cloudflare's page rewrites, which break
 * Livewire and Alpine: `Cache-Control: no-transform` stops Email Address
 * Obfuscation and other body rewrites, and `data-cfasync="false"` keeps
 * Rocket Loader from deferring the app's scripts.
 */
final class CloudflareNetwork
{
    public const string KEYWORD = 'cloudflare';

    /**
     * Cloudflare edge ranges, as published at https://www.cloudflare.com/ips.
     *
     * @var list<string>
     */
    public const array RANGES = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    /**
     * Replace the `cloudflare` keyword in a TRUSTED_PROXIES value with
     * Cloudflare's ranges. Other entries, and "*", pass through unchanged.
     */
    public static function expandTrustedProxies(?string $proxies): ?string
    {
        if ($proxies === null || trim($proxies) === '*') {
            return $proxies;
        }

        $entries = [];

        foreach (explode(',', $proxies) as $entry) {
            $entry = trim($entry);

            if (strcasecmp($entry, self::KEYWORD) === 0) {
                array_push($entries, ...self::RANGES);
            } elseif ($entry !== '') {
                $entries[] = $entry;
            }
        }

        return implode(',', array_unique($entries));
    }

    /**
     * Mark an HTML response so Cloudflare serves it as the app sent it.
     */
    public static function protectHtml(SymfonyResponse $response): void
    {
        if (! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            return;
        }

        $response->headers->addCacheControlDirective('no-transform');

        if (! $response instanceof Response) {
            return;
        }

        $content = $response->getContent();

        if (! is_string($content) || ! str_contains($content, '<script')) {
            return;
        }

        // setContent() replaces the original view, which tests and listeners inspect.
        $original = $response->original;
        $response->setContent(self::excludeScriptsFromRocketLoader($content));
        $response->original = $original;
    }

    /**
     * Add `data-cfasync="false"` to every script tag that lacks it. Rocket
     * Loader only honors the attribute ahead of `src`, so it goes first.
     */
    public static function excludeScriptsFromRocketLoader(string $html): string
    {
        return preg_replace('~<script(?=[\s>])(?![^>]*\bdata-cfasync\s*=)~i', '<script data-cfasync="false"', $html) ?? $html;
    }
}
