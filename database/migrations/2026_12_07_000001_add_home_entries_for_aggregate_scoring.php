<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Club members operating away from the club site (ARRL Field Day
     * aggregate club scoring). Each member's home entry is its own event,
     * tied to the club's event by club_event_id rather than linked_event_id,
     * which means "same site". The club event holds the join settings.
     */
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->foreignId('club_event_id')->nullable()->after('linked_event_id')
                ->constrained('events')->nullOnDelete();
            $table->boolean('aggregate_enabled')->default(false)->after('setup_started_early');
            $table->boolean('aggregate_requires_approval')->default(false)->after('aggregate_enabled');
            $table->string('aggregate_join_token', 64)->nullable()->unique()->after('aggregate_requires_approval');
        });

        Schema::table('event_configurations', function (Blueprint $table) {
            $table->foreignId('owner_user_id')->nullable()->after('created_by_user_id')
                ->constrained('users')->nullOnDelete();
            $table->string('club_status', 20)->nullable()->after('owner_user_id');
            $table->unsignedSmallInteger('participant_count_override')->nullable()->after('transmitter_count');
        });
    }

    public function down(): void
    {
        Schema::table('event_configurations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('owner_user_id');
            $table->dropColumn(['club_status', 'participant_count_override']);
        });

        Schema::table('events', function (Blueprint $table) {
            $table->dropUnique(['aggregate_join_token']);
            $table->dropConstrainedForeignId('club_event_id');
            $table->dropColumn(['aggregate_enabled', 'aggregate_requires_approval', 'aggregate_join_token']);
        });
    }
};
