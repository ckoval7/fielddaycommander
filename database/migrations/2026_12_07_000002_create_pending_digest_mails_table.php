<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Emails held back to go out together as one digest per recipient.
     *
     * Each row keeps the digest line rendered when the email was raised, plus
     * the serialized notification so a lone email can still go out in full.
     */
    public function up(): void
    {
        Schema::create('pending_digest_mails', function (Blueprint $table) {
            $table->id();
            $table->morphs('notifiable');
            $table->string('digest_group', 50);
            $table->string('section');
            $table->text('line');
            $table->string('url')->nullable();
            $table->longText('notification');
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_digest_mails');
    }
};
