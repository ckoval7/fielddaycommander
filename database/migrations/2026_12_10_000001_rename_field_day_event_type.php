<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Names the FD event type "ARRL Field Day" so it reads apart from Winter
 * Field Day. Leaves a name an admin has already changed alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('event_types')->where('code', 'FD')->where('name', 'Field Day')->update(['name' => 'ARRL Field Day']);
    }

    public function down(): void
    {
        DB::table('event_types')->where('code', 'FD')->where('name', 'ARRL Field Day')->update(['name' => 'Field Day']);
    }
};
