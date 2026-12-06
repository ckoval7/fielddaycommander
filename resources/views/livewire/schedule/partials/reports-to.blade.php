{{-- SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org> --}}
{{-- SPDX-License-Identifier: GPL-3.0-or-later --}}
{{--
    Who a shift's volunteers report to: the role, then whoever holds it at the time.
    Expects $role (ShiftRole|null) and $people (Collection of User).
--}}
@if($role)
    <div class="text-sm text-base-content/70 flex items-start gap-1.5" data-testid="reports-to">
        <x-icon name="phosphor-arrow-bend-left-up" class="w-4 h-4 mt-0.5 shrink-0" />
        <span class="min-w-0 break-words">
            Report to <span class="font-medium text-base-content">{{ $role->tactical_callsign ?: $role->name }}</span>:
            @if($people->isEmpty())
                <span class="italic">nobody scheduled yet</span>
            @else
                {{ $people->map(fn ($person) => collect([trim($person->first_name.' '.$person->last_name), $person->call_sign])->filter()->implode(', '))->implode('; ') }}
            @endif
        </span>
    </div>
@endif
