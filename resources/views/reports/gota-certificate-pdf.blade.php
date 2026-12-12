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
        body { font-family: DejaVu Sans, sans-serif; font-size: 16px; line-height: 1.2; background: #fff; }
        /* One pixel short of the sheet, or dompdf starts a blank page. */
        .page { position: relative; width: 1056px; height: 815px; overflow: hidden; }
        .page-break { page-break-before: always; }
        .background { position: absolute; top: 0; left: 0; width: 1056px; height: 816px; }
        .logo { position: absolute; text-align: center; }
        table { border-collapse: collapse; table-layout: fixed; }

        /* One type scale for every design, so each certificate shows the
           same things at the same sizes. Only the name and the story line
           shrink, and only when they would run off their line; other values
           wrap onto a second line instead. */
        .presented, .name, .story, .welcome, .message { position: absolute; text-align: center; }
        .presented { font-size: 24px; white-space: nowrap; }
        .name { font-size: 30px; font-weight: bold; white-space: nowrap; }
        .name .call, .list .call { font-weight: normal; font-family: DejaVu Sans Mono, monospace; }
        .story { font-size: 18px; white-space: nowrap; }
        .welcome, .message { font-size: 18px; font-weight: bold; }
        .facts { position: absolute; }
        .facts td { vertical-align: top; text-align: center; }
        /* Two lines tall, text on the bottom line, so a wrapped value keeps
           the labels in its row level. */
        .facts .value-box { width: 100%; }
        .facts .value { height: 44px; line-height: 20px; vertical-align: bottom; padding-bottom: 3px; font-size: 16px; font-weight: bold; }
        .label { margin-top: 4px; font-size: 13px; font-weight: bold; }
        .detail { margin-top: 2px; font-size: 12px; white-space: nowrap; }

        /* Radio shack: slate ink with amber accents, two rows of facts. */
        .radio-shack { color: #213847; }
        .radio-shack .logo { top: 62px; left: 40px; width: 155px; height: 140px; }
        .radio-shack .presented { top: 212px; left: 172px; right: 172px; font-weight: bold; }
        .radio-shack .name { top: 243px; left: 172px; right: 172px; height: 50px; line-height: 44px; border-bottom: 2px solid #213847; }
        .radio-shack .story { top: 308px; left: 60px; right: 60px; font-weight: bold; }
        .radio-shack .facts { left: 100px; width: 856px; }
        .radio-shack .facts td.cell { padding: 0 22px; }
        .radio-shack .value { border-bottom: 2px solid #213847; }
        .radio-shack .detail { color: #8a5a10; }
        .radio-shack .row-one { top: 334px; }
        .radio-shack .row-two { top: 442px; }
        .radio-shack .welcome { top: 526px; left: 172px; right: 172px; }

        /* Woodland: forest green serif, the same two rows. */
        .woodland { color: #333a33; font-family: DejaVu Serif, serif; }
        .woodland .logo { top: 70px; left: 105px; width: 150px; height: 125px; }
        .woodland .presented { top: 236px; left: 206px; right: 206px; font-style: italic; }
        .woodland .name { top: 272px; left: 206px; right: 206px; height: 50px; line-height: 44px; color: #1f4d25; border-bottom: 2px solid #2f5a32; }
        .woodland .story { top: 340px; left: 60px; right: 60px; font-style: italic; }
        .woodland .facts { left: 150px; width: 756px; }
        .woodland .facts td.cell { padding: 0 20px; }
        .woodland .value { color: #1f4d25; border-bottom: 1.5px solid #2f5a32; }
        .woodland .label { font-weight: normal; }
        .woodland .detail { color: #7a5c14; }
        .woodland .row-one { top: 366px; }
        .woodland .row-two { top: 482px; }
        .woodland .welcome { top: 570px; left: 206px; right: 206px; font-style: italic; color: #1f4d25; }

        /* Red, white and blue: the same facts as a list of labelled lines,
           as on a form. */
        .patriotic { color: #1b2f5e; }
        .patriotic .logo { top: 58px; left: 50px; width: 144px; height: 124px; }
        .patriotic .list { position: absolute; top: 290px; left: 191px; width: 675px; table-layout: auto; }
        .patriotic .list td { height: 32px; vertical-align: bottom; padding-bottom: 3px; line-height: 20px; }
        .patriotic .list .list-label { width: 190px; font-size: 16px; font-weight: bold; }
        .patriotic .list .list-value { width: 485px; font-size: 16px; border-bottom: 1.5px solid #1b2f5e; padding-left: 6px; }
        .patriotic .list .name-row td { height: 42px; }
        .patriotic .list .name-value { font-size: 30px; line-height: 34px; font-weight: bold; white-space: nowrap; }
        .patriotic .message { top: 590px; left: 200px; right: 200px; font-style: italic; line-height: 1.4; }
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
        $welcome = 'Welcome to amateur radio!';
        $club = $club_name ?: $station_callsign;
        $miles = $farthest ? number_format($farthest['miles']).' miles away' : null;
        $join = fn (?string ...$parts): ?string => collect($parts)->filter()->implode(' · ') ?: null;

        // The same facts on every design. The two-row designs put a section's
        // state on the small lines under it; the list puts it all on one line.
        $facts = [[
            'label' => 'First contact',
            'value' => $first['section'] ?: $first['callsign'],
            'detail' => [$first['section'] ? $join($first['state'], $first['callsign']) : null],
            'line' => $join($first['location'] ?: $first['callsign'], $first['location'] ? $first['callsign'] : null),
        ]];
        if ($farthest) {
            $facts[] = [
                'label' => 'Farthest contact',
                'value' => $farthest['section'],
                'detail' => [$join($farthest['state'], $farthest['callsign']), $miles],
                'line' => $join($farthest['location'], $farthest['callsign'], $miles),
            ];
        }
        $facts[] = ['label' => 'Radio contacts', 'value' => number_format($count), 'detail' => ['from '.$gota], 'line' => number_format($count).' from '.$gota];

        $details = [
            ['label' => 'Date', 'value' => $event_date, 'share' => 30],
            ['label' => 'Club', 'value' => $club, 'share' => 40],
            ['label' => 'Presented by', 'value' => '', 'share' => 30],
        ];

        // Shrink a line that must stay on one line until it fits, allowing
        // about 0.7 em per character (DejaVu bold runs wide).
        $fit = fn (string $text, float $max, float $width): float => round(min($max, $width / (0.7 * max(1, mb_strlen($text)))), 1);
        // These match each design's logo box height in the styles above.
        $logoBoxHeight = ['radio-shack' => 140, 'woodland' => 125, 'patriotic' => 124][$design] ?? 120;
        $nameLength = $certificate['name'].($certificate['callsign'] ? '  '.$certificate['callsign'] : '');
    @endphp
    <div class="page {{ $design }}{{ $loop->first ? '' : ' page-break' }}">
        <img class="background" src="{{ $background }}" alt="" />
        @if ($logo)
            <div class="logo"><img src="{{ $logo['src'] }}" width="{{ $logo['width'] }}" height="{{ $logo['height'] }}" style="margin-top: {{ max(0, intdiv($logoBoxHeight - $logo['height'], 2)) }}px;" alt="" /></div>
        @endif

        @if ($design === 'patriotic')
            <table class="list" role="presentation"><tbody>
                <tr class="name-row"><td class="list-label" style="width: 190px;">Awarded to:</td><td class="list-value" style="width: 485px;"><span class="name-value" style="font-size: {{ $fit($nameLength, 30, 470) }}px;">{{ $certificate['name'] }}@if ($certificate['callsign'])&nbsp;&nbsp;<span class="call">{{ $certificate['callsign'] }}</span>@endif</span></td></tr>
                @foreach ($facts as $fact)
                    <tr><td class="list-label">{{ $fact['label'] }}:</td><td class="list-value">{{ $fact['line'] }}</td></tr>
                @endforeach
                @foreach ($details as $detail)
                    <tr><td class="list-label">{{ $detail['label'] }}:</td><td class="list-value">{{ $detail['value'] }}</td></tr>
                @endforeach
            </tbody></table>
            <div class="message">{{ ucfirst($story) }}. {{ $welcome }}</div>
        @else
            <div class="presented">Presented to</div>
            <div class="name" style="font-size: {{ $fit($nameLength, 30, 700) }}px;">{{ $certificate['name'] }}@if ($certificate['callsign'])&nbsp;&nbsp;<span class="call">{{ $certificate['callsign'] }}</span>@endif</div>
            <div class="story" style="font-size: {{ $fit($story, 18, 1000) }}px;">{{ $story }}</div>
            @foreach ([['row-one', $facts, true], ['row-two', $details, false]] as [$row, $cells, $withDetail])
                <table class="facts {{ $row }}" role="presentation"><tbody><tr>
                    @foreach ($cells as $cell)
                        @php($share = $cell['share'] ?? 100 / count($cells))
                        <td class="cell" style="width: {{ round($share, 3) }}%;">
                            <table class="value-box" role="presentation"><tbody><tr><td class="value">{{ $cell['value'] }}</td></tr></tbody></table>
                            <div class="label">{{ $cell['label'] }}</div>
                            @if ($withDetail)
                                @foreach (array_filter($cell['detail']) as $line)<div class="detail">{{ $line }}</div>@endforeach
                            @endif
                        </td>
                    @endforeach
                </tr></tbody></table>
            @endforeach
            <div class="welcome">{{ $welcome }}</div>
        @endif
    </div>
@endforeach
</body>
</html>
