{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
{{--
    A self-contained copy of the public page for hosting to show while the
    club runs its event on its own server. Everything is inline: no scripts,
    forms, fonts or other files, so it makes no requests. Keep it that way.
--}}
@php
    $start = $event?->start_time?->copy()->timezone($timezone);
    $end = $event?->end_time?->copy()->timezone($timezone);
    $place = collect([$config?->city, $config?->state])->filter()->implode(', ');
    $phoneHref = $config?->public_contact_phone ? preg_replace('/(?!^\+)[^0-9]/', '', trim($config->public_contact_phone)) : null;
    $showVisit = $config && $config->is_open_to_public && ($config->public_directions || $config->public_visiting_hours || $config->public_contact_email || $config->public_contact_phone || $config->public_website_url || $config->public_description);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{{ $eventName ? "{$title}: {$eventName}" : $title }}</title>
<style>
:root{--bg:#fff;--surface:#f6f7f9;--border:#e3e5e8;--text:#1d1d20;--muted:#55565c;--primary:hsl(223,71%,40%);--on-primary:#fff;color-scheme:light dark}
@media (prefers-color-scheme:dark){:root{--bg:#16171a;--surface:#1f2024;--border:#33353a;--text:#ececee;--muted:#a9aab0;--primary:hsl(223,80%,72%);--on-primary:#0d1020}}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--text);font:16px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif}
main{max-width:42rem;margin:0 auto;padding:2rem 1rem 3rem}
header{text-align:center;margin-bottom:2rem}
.logo{width:6rem;height:6rem;object-fit:contain;display:block;margin:0 auto 1rem}
h1{font-size:2.25rem;line-height:1.15;margin:0 0 .4rem;overflow-wrap:anywhere}
h2{font-size:1.35rem;margin:0 0 .75rem}
h3{font-size:1rem;margin:1rem 0 .2rem}
p{margin:0 0 .5rem}
.event{font-size:1.25rem;color:var(--muted);margin-bottom:.25rem}
.muted{color:var(--muted)}
.pill{display:inline-block;margin-top:.75rem;padding:.4rem 1rem;border-radius:999px;background:var(--surface);border:1px solid var(--border);font-weight:600}
.on-air{background:var(--primary);color:var(--on-primary);border-radius:.75rem;padding:1.25rem;margin:0 0 2rem;text-align:center}
.on-air h2{margin-bottom:.35rem}
.on-air p{margin:0}
.on-air .callsigns{margin-top:.5rem;font-weight:600;overflow-wrap:anywhere}
section{border-top:1px solid var(--border);padding-top:1.5rem;margin-top:1.5rem}
.pre{white-space:pre-line;overflow-wrap:anywhere}
a{color:var(--primary);overflow-wrap:anywhere}
ul{padding-left:1.1rem;margin:0}
footer{margin-top:2.5rem;text-align:center;font-size:.875rem;color:var(--muted)}
</style>
</head>
<body>
<main>
<header>
@if($logo)
<img class="logo" src="{{ $logo }}" alt="">
@endif
<h1>{{ $title }}</h1>
@if($eventName && $eventName !== $title)
<p class="event">{{ $eventName }}</p>
@endif
@if($tagline)
<p class="muted">{{ $tagline }}</p>
@endif
@if($start && $end)
<p class="muted">{{ $start->format('F j, Y g:i A') }} &ndash; {{ $end->format('F j, Y g:i A T') }}</p>
@endif
@if($place)
<p class="muted">{{ $place }}</p>
@endif
@if($config?->talk_in_frequency)
<p class="pill">Talk-in: {{ $config->talk_in_frequency }}</p>
@endif
</header>

<div class="on-air">
<h2>On the air</h2>
<p>The club is operating from its field site. Check back here after the event for results.</p>
@if(count($siteCallsigns) > 1)
<p class="callsigns">Callsigns at this site: {{ implode(', ', $siteCallsigns) }}</p>
@endif
</div>

{!! $marker !!}

@if($welcome)
<p class="pre">{{ $welcome }}</p>
@endif

@if($showVisit)
<section>
<h2>Visit us</h2>
<p><strong>Open to the public</strong>@if($config->club_name) · Hosted by {{ $config->club_name }}@endif</p>
@if($config->public_description)
<p class="pre">{{ $config->public_description }}</p>
@endif
@if($config->public_directions)
<h3>Finding us</h3>
<p class="pre">{{ $config->public_directions }}</p>
@endif
@if($config->public_visiting_hours)
<h3>Best times to visit</h3>
<p class="pre">{{ $config->public_visiting_hours }}</p>
@endif
@if($config->talk_in_frequency)
<h3>Talk-in frequency</h3>
<p>{{ $config->talk_in_frequency }}</p>
@endif
@if($config->public_contact_email || $config->public_contact_phone || $config->public_website_url)
<h3>Contact</h3>
<ul>
@if($config->public_contact_email)
<li>Email: <a href="mailto:{{ $config->public_contact_email }}">{{ $config->public_contact_email }}</a></li>
@endif
@if($config->public_contact_phone)
<li>Phone: <a href="tel:{{ $phoneHref }}">{{ $config->public_contact_phone }}</a></li>
@endif
@if($config->public_website_url && preg_match('#^https?://#i', $config->public_website_url))
<li>Website: <a href="{{ $config->public_website_url }}" rel="noopener nofollow">{{ $config->public_website_url }}</a></li>
@endif
</ul>
@endif
</section>
@endif

<footer>Field Day Commander</footer>
</main>
</body>
</html>
