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
 * Livewire and Alpine: `<!--email_off-->` comments around the whole document
 * keep Email Address Obfuscation off every address on the page, and
 * `data-cfasync="false"` keeps Rocket Loader from deferring the app's
 * scripts. Both live in the body, not in a `Cache-Control: no-transform`
 * header, because that header also stops Cloudflare compressing the page.
 */
final class CloudflareNetwork
{
    public const string KEYWORD = 'cloudflare';

    public const string EMAIL_OFF = '<!--email_off-->';

    public const string EMAIL_ON = '<!--/email_off-->';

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
        if (! $response instanceof Response || ! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            return;
        }

        $content = $response->getContent();

        if (! is_string($content) || trim($content) === '') {
            return;
        }

        // setContent() replaces the original view, which tests and listeners inspect.
        $original = $response->original;
        $response->setContent(self::excludeEmailsFromObfuscation(self::excludeScriptsFromRocketLoader($content)));
        $response->original = $original;
    }

    /**
     * Wrap a page in Cloudflare's `<!--email_off-->` comments, just inside
     * its `<html>` tag so the doctype stays first and the page stays in
     * standards mode. Fragments (Livewire renders, partials) are left alone,
     * since a comment ahead of a component's root breaks it. Cloudflare
     * doesn't nest the comments, so views shouldn't add their own.
     */
    public static function excludeEmailsFromObfuscation(string $html): string
    {
        if (str_contains($html, self::EMAIL_OFF) || preg_match('~<html\b[^>]*>~i', $html, $opening, PREG_OFFSET_CAPTURE) !== 1) {
            return $html;
        }

        $start = $opening[0][1] + strlen($opening[0][0]);
        $end = strripos($html, '</html');

        if ($end === false || $end < $start) {
            $end = strlen($html);
        }

        return substr($html, 0, $start).self::EMAIL_OFF
            .substr($html, $start, $end - $start)
            .self::EMAIL_ON.substr($html, $end);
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
