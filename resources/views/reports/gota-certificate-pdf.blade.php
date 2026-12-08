{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <ckoval7@gmail.com>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8" />
    <title>I Made It On the Air! · {{ $event_name }}</title>
    <style>
        * { padding: 0; box-sizing: border-box; }
        body, body * { margin: 0; }
        /* The artwork fills the sheet, so the page has no margin. Letter
           landscape at 96 dpi is 1056 by 816 px. */
        @page { margin: 0; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 14px; line-height: 1.2; background: #fff; }
        /* One pixel short of the sheet, or dompdf starts a blank page. */
        .page { position: relative; width: 1056px; height: 815px; overflow: hidden; }
        .page-break { page-break-before: always; }
        .background { position: absolute; top: 0; left: 0; width: 1056px; height: 816px; }
        .logo { position: absolute; text-align: center; }
        .presented, .name, .story, .message, .credit { position: absolute; text-align: center; white-space: nowrap; }
        .name { font-weight: bold; }
        .name .call { font-weight: normal; font-family: DejaVu Sans Mono, monospace; }
        table { border-collapse: collapse; table-layout: fixed; }
        .facts { position: absolute; }
        .facts td { vertical-align: top; text-align: center; }
        .value { height: 28px; line-height: 23px; white-space: nowrap; overflow: hidden; font-weight: bold; }
        .label { margin-top: 4px; font-size: 13px; font-weight: bold; }
        .detail { margin-top: 2px; font-size: 11px; white-space: nowrap; }

        /* Radio shack: slate ink with amber accents, two rows of facts. */
        .radio-shack { color: #213847; }
        .radio-shack .logo { top: 62px; left: 40px; width: 155px; height: 140px; }
        .radio-shack .presented { top: 212px; left: 172px; right: 172px; font-size: 24px; font-weight: bold; }
        .radio-shack .name { top: 241px; left: 172px; right: 172px; height: 52px; line-height: 46px; border-bottom: 2px solid #213847; }
        .radio-shack .story { top: 312px; left: 60px; right: 60px; font-size: 18px; font-weight: bold; }
        .radio-shack .facts { left: 100px; width: 856px; }
        .radio-shack .facts td { padding: 0 22px; }
        .radio-shack .value { border-bottom: 2px solid #213847; }
        .radio-shack .detail { color: #8a5a10; }
        .radio-shack .row-one { top: 356px; }
        .radio-shack .row-two { top: 446px; }

        /* Woodland: forest green serif, the same two rows. */
        .woodland { color: #333a33; font-family: DejaVu Serif, serif; }
        .woodland .logo { top: 70px; left: 105px; width: 150px; height: 125px; }
        .woodland .presented { top: 236px; left: 206px; right: 206px; font-size: 24px; font-style: italic; }
        .woodland .name { top: 270px; left: 206px; right: 206px; height: 52px; line-height: 46px; color: #1f4d25; border-bottom: 2px solid #2f5a32; }
        .woodland .story { top: 356px; left: 60px; right: 60px; font-size: 18px; font-style: italic; }
        .woodland .facts { left: 150px; width: 756px; }
        .woodland .facts td { padding: 0 20px; }
        .woodland .value { color: #1f4d25; border-bottom: 1.5px solid #2f5a32; }
        .woodland .label { font-weight: normal; }
        .woodland .detail { color: #7a5c14; }
        .woodland .row-one { top: 404px; }
        .woodland .row-two { top: 494px; }

        /* Red, white and blue: a list of labelled lines, as on a form. */
        .patriotic { color: #1b2f5e; }
        .patriotic .logo { top: 58px; left: 50px; width: 144px; height: 124px; }
        .patriotic .list { position: absolute; top: 280px; left: 191px; width: 675px; table-layout: auto; }
        .patriotic .list td { height: 34px; vertical-align: bottom; padding-bottom: 3px; white-space: nowrap; overflow: hidden; }
        .patriotic .list .list-label { width: 205px; font-size: 18px; font-weight: bold; }
        .patriotic .list .list-value { width: 470px; font-size: 17px; border-bottom: 1.5px solid #1b2f5e; padding-left: 6px; }
        .patriotic .list .list-value .name-value { font-weight: bold; }
        .patriotic .list .list-value .call { font-family: DejaVu Sans Mono, monospace; }
        .patriotic .message { top: 580px; left: 230px; right: 230px; font-size: 18px; font-weight: bold; font-style: italic; line-height: 1.4; white-space: normal; }
    </style>
</head>
<body>
@foreach ($certificates as $certificate)
    @php
        $gota = $gota_callsign ?: $station_callsign;
        $count = $certificate['contact_count'];
        $first = $certificate['first_contact'];
        // With one contact, the farthest is the first one again.
        $farthest = $count > 1 ? $certificate['farthest'] : null;
        $contacts = trans_choice(':count radio contact|:count radio contacts', $count, ['count' => number_format($count)]);
        $story = "for making {$contacts} from {$gota} during {$event_name}";

        $firstValue = $first['location'] ?: $first['callsign'];
        $firstDetail = $first['location'] ? $first['callsign'] : null;
        $farthestDetail = $farthest ? $farthest['callsign'].' · '.number_format($farthest['miles']).' miles away' : null;

        $facts = [['label' => 'First contact', 'value' => $firstValue, 'detail' => $firstDetail]];
        if ($farthest) {
            $facts[] = ['label' => 'Farthest contact', 'value' => $farthest['location'], 'detail' => $farthestDetail];
        }
        $facts[] = ['label' => 'Radio contacts', 'value' => number_format($count), 'detail' => 'from '.$gota];

        $details = [
            ['label' => 'Date', 'value' => $event_date, 'share' => 30],
            ['label' => 'Club', 'value' => $club_name ?: $station_callsign, 'share' => 40],
            ['label' => 'Presented by', 'value' => '', 'share' => 30],
        ];

        // Shrink long text to fit its line, allowing about 0.7 em per character (DejaVu runs wide).
        $fit = fn (string $text, float $max, float $width): float => round(min($max, $width / (0.7 * max(1, mb_strlen($text)))), 1);
        // These match each design's logo box height and facts table (width,
        // cell side padding) in the styles above.
        $logoBoxHeight = ['radio-shack' => 140, 'woodland' => 125, 'patriotic' => 124][$design] ?? 120;
        [$factsWidth, $cellPadding] = ['radio-shack' => [856, 22], 'woodland' => [756, 20]][$design] ?? [756, 20];
        $nameLength = $certificate['name'].($certificate['callsign'] ? '  '.$certificate['callsign'] : '');
    @endphp
    <div class="page {{ $design }}{{ $loop->first ? '' : ' page-break' }}">
        <img class="background" src="{{ $background }}" alt="" />
        @if ($logo)
            <div class="logo"><img src="{{ $logo['src'] }}" width="{{ $logo['width'] }}" height="{{ $logo['height'] }}" style="margin-top: {{ max(0, intdiv($logoBoxHeight - $logo['height'], 2)) }}px;" alt="" /></div>
        @endif

        @if ($design === 'patriotic')
            <table class="list"><tbody>
                <tr><td class="list-label" style="width: 205px;">Awarded to:</td><td class="list-value" width="470" style="font-size: {{ $fit($nameLength, 24, 450) }}px;"><span class="name-value">{{ $certificate['name'] }}</span>@if ($certificate['callsign'])&nbsp;&nbsp;<span class="call">{{ $certificate['callsign'] }}</span>@endif</td></tr>
                <tr><td class="list-label">First contact:</td><td class="list-value">{{ $firstValue }}@if ($firstDetail) · {{ $firstDetail }}@endif</td></tr>
                @if ($farthest)
                    <tr><td class="list-label">Farthest contact:</td><td class="list-value" style="font-size: {{ $fit($farthest['location'].' · '.$farthestDetail, 17, 450) }}px;">{{ $farthest['location'] }} · {{ $farthestDetail }}</td></tr>
                @endif
                <tr><td class="list-label">Radio contacts:</td><td class="list-value">{{ number_format($count) }} from {{ $gota }}</td></tr>
                <tr><td class="list-label">Date:</td><td class="list-value">{{ $event_date }}</td></tr>
                <tr><td class="list-label">Club:</td><td class="list-value" style="font-size: {{ $fit($club_name ?: $station_callsign, 17, 450) }}px;">{{ $club_name ?: $station_callsign }}</td></tr>
                <tr><td class="list-label">Presented by:</td><td class="list-value"></td></tr>
            </tbody></table>
            <div class="message">{{ ucfirst($story) }}. Welcome to amateur radio!</div>
        @else
            <div class="presented">Presented to</div>
            <div class="name" style="font-size: {{ $fit($nameLength, 38, 620) }}px;">{{ $certificate['name'] }}@if ($certificate['callsign'])&nbsp;&nbsp;<span class="call">{{ $certificate['callsign'] }}</span>@endif</div>
            <div class="story" style="font-size: {{ $fit($story, 18, 1000) }}px;">{{ $story }}</div>
            @foreach ([['row-one', $facts, true], ['row-two', $details, false]] as [$row, $cells, $withDetail])
                <table class="facts {{ $row }}"><tbody><tr>
                    @foreach ($cells as $cell)
                        @php($share = $cell['share'] ?? 100 / count($cells))
                        <td style="width: {{ round($share, 3) }}%;">
                            <div class="value" style="font-size: {{ $fit($cell['value'], 18, $factsWidth * $share / 100 - 2 * $cellPadding) }}px;">{{ $cell['value'] }}</div>
                            <div class="label">{{ $cell['label'] }}</div>
                            @if ($withDetail && ($cell['detail'] ?? null))<div class="detail">{{ $cell['detail'] }}</div>@endif
                        </td>
                    @endforeach
                </tr></tbody></table>
            @endforeach
        @endif
    </div>
@endforeach
</body>
</html>
