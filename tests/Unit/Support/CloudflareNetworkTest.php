<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Support\CloudflareNetwork;

it('expands the cloudflare keyword into the edge ranges and keeps other entries', function () {
    $proxies = explode(',', CloudflareNetwork::expandTrustedProxies('127.0.0.1, Cloudflare ,10.0.0.5'));

    expect($proxies)
        ->toBe(['127.0.0.1', ...CloudflareNetwork::RANGES, '10.0.0.5']);
});

it('leaves values without the keyword, wildcards and unset values alone', function (?string $value, ?string $expected) {
    expect(CloudflareNetwork::expandTrustedProxies($value))->toBe($expected);
})->with([
    'list' => ['127.0.0.1,::1', '127.0.0.1,::1'],
    'wildcard' => ['*', '*'],
    'unset' => [null, null],
]);

it('keeps every published range a valid CIDR', function () {
    foreach (CloudflareNetwork::RANGES as $range) {
        [$address, $bits] = explode('/', $range);

        expect(filter_var($address, FILTER_VALIDATE_IP))->not->toBeFalse($range)
            ->and((int) $bits)->toBeLessThanOrEqual(str_contains($address, ':') ? 128 : 32);
    }
});

it('marks every script tag so rocket loader skips it, ahead of src', function () {
    $html = '<script>a()</script><script src="/app.js" type="module"></script><SCRIPT defer src="/b.js"></SCRIPT>';

    expect(CloudflareNetwork::excludeScriptsFromRocketLoader($html))->toBe(
        '<script data-cfasync="false">a()</script><script data-cfasync="false" src="/app.js" type="module"></script><script data-cfasync="false" defer src="/b.js"></SCRIPT>'
    );
});

it('leaves scripts that already opt in or out alone and ignores lookalike tags', function () {
    $html = '<script data-cfasync="true" src="/x.js"></script><scripts></scripts><noscript></noscript>';

    expect(CloudflareNetwork::excludeScriptsFromRocketLoader($html))->toBe($html);
});

it('wraps a page in email_off comments inside the doctype and html tag', function () {
    $html = "<!DOCTYPE html>\n<html lang=\"en\"><head></head><body>a@example.com</body></html>\n";

    expect(CloudflareNetwork::excludeEmailsFromObfuscation($html))->toBe(
        "<!DOCTYPE html>\n<html lang=\"en\"><!--email_off--><head></head><body>a@example.com</body><!--/email_off--></html>\n"
    );
});

it('leaves fragments and pages already wrapped alone', function () {
    $once = CloudflareNetwork::excludeEmailsFromObfuscation('<html><body>a@example.com</body></html>');

    expect($once)->toBe('<html><!--email_off--><body>a@example.com</body><!--/email_off--></html>')
        ->and(CloudflareNetwork::excludeEmailsFromObfuscation($once))->toBe($once)
        ->and(CloudflareNetwork::excludeEmailsFromObfuscation('<div><p>a@example.com</p></div>'))->toBe('<div><p>a@example.com</p></div>');
});
