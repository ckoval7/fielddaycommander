<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fix "versed else trained" in the CPR/AED safety checklist item that was
 * already copied into existing events.
 */
return new class extends Migration
{
    private const OLD_LABEL = 'First Aid - CPR - AED versed else trained participant/s on site for full Field Day period';

    private const NEW_LABEL = 'First Aid - CPR - AED versed or trained participant/s on site for full Field Day period';

    public function up(): void
    {
        $this->relabel(self::OLD_LABEL, self::NEW_LABEL);
    }

    public function down(): void
    {
        $this->relabel(self::NEW_LABEL, self::OLD_LABEL);
    }

    /**
     * The items live in safety_checklist_items until the checklist records
     * migration moves them to checklist_items, which may run before or
     * after this one.
     */
    private function relabel(string $from, string $to): void
    {
        foreach (['safety_checklist_items', 'checklist_items'] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->where('label', $from)->update(['label' => $to]);
            }
        }
    }
};
