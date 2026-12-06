<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A shift can name the role its volunteers report to, and a shift role can
 * name the ICS position it fills on the ICS-203.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->foreignId('reports_to_shift_role_id')->nullable()->after('shift_role_id')->constrained('shift_roles')->nullOnDelete();
        });

        Schema::table('shift_roles', function (Blueprint $table) {
            $table->string('ics_position', 40)->nullable()->after('tactical_callsign');
        });
    }

    public function down(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reports_to_shift_role_id');
        });

        Schema::table('shift_roles', function (Blueprint $table) {
            $table->dropColumn('ics_position');
        });
    }
};
