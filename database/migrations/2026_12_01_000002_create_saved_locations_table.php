<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Saved locations: a site's location details kept for reuse, so the next
     * event at the same park (or a second callsign at the same site) can copy
     * them into its configuration instead of typing them again.
     */
    public function up(): void
    {
        Schema::create('saved_locations', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('grid_square', 6)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('state', 100)->nullable();
            $table->foreignId('section_id')->nullable()->constrained('sections')->nullOnDelete();
            $table->string('talk_in_frequency', 50)->nullable();
            $table->text('public_directions')->nullable();
            $table->integer('guestbook_detection_radius')->default(500);
            $table->json('guestbook_local_subnets')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('event_configurations', function (Blueprint $table) {
            $table->foreignId('saved_location_id')->nullable()->after('talk_in_frequency')
                ->constrained('saved_locations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('event_configurations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('saved_location_id');
        });

        Schema::dropIfExists('saved_locations');
    }
};
