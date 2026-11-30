<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notes added by hand to an ICS-214 activity log. Each note is about one
 * person or one station; the rest of the log comes from data the app
 * already has.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_log_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_configuration_id')->constrained('event_configurations')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignId('station_id')->nullable()->constrained('stations')->cascadeOnDelete();
            $table->timestamp('logged_at');
            $table->string('note', 500);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['event_configuration_id', 'logged_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_log_notes');
    }
};
