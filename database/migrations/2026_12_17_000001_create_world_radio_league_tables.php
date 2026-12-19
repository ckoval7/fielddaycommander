<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('world_radio_league_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_configuration_id')->unique()->constrained('event_configurations')->cascadeOnDelete();
            $table->text('api_key');
            $table->json('account')->nullable();
            $table->string('logbook_id', 36)->nullable();
            $table->string('logbook_name', 100)->nullable();
            $table->boolean('live_sync_enabled')->default(false);
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('paused_until')->nullable();
            $table->string('last_error_code', 40)->nullable();
            $table->string('last_error_message', 500)->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->index('live_sync_enabled');
        });

        Schema::create('world_radio_league_uploads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_configuration_id')->constrained('event_configurations')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('import_id', 36)->nullable();
            $table->string('status', 30);
            $table->unsignedInteger('contact_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->json('counts')->nullable();
            $table->string('error_code', 40)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            // Named by hand: the default name passes MySQL's 64-character limit.
            $table->index(['event_configuration_id', 'created_at'], 'wrl_uploads_config_created_index');
        });

        Schema::create('world_radio_league_contact_syncs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->unique()->constrained('contacts')->cascadeOnDelete();
            $table->foreignId('event_configuration_id')->constrained('event_configurations')->cascadeOnDelete();
            $table->string('wrl_contact_id', 36)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamp('contact_updated_at')->nullable();
            $table->string('skipped_reason', 40)->nullable();
            $table->string('error_code', 40)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamps();

            $table->index(['event_configuration_id', 'wrl_contact_id'], 'wrl_contact_syncs_config_wrl_id_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('world_radio_league_contact_syncs');
        Schema::dropIfExists('world_radio_league_uploads');
        Schema::dropIfExists('world_radio_league_connections');
    }
};
