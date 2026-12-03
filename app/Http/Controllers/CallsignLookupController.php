<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Http\Controllers;

use App\Services\CallsignLookupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Name suggestions for forms that aren't Livewire components, such as
 * registration. Livewire forms use PrefillsFromCallsign instead.
 */
class CallsignLookupController extends Controller
{
    public function __invoke(Request $request, CallsignLookupService $lookup): JsonResponse
    {
        $result = $lookup->lookup((string) $request->query('callsign'));

        if ($result === null) {
            return response()->json(['found' => false]);
        }

        return response()->json([
            'found' => true,
            'first_name' => $result->firstName,
            'last_name' => $result->lastName,
        ]);
    }
}
