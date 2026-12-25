<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

return [

    /*
    |--------------------------------------------------------------------------
    | Direct External Logger Listeners
    |--------------------------------------------------------------------------
    |
    | Whether this server may run the N1MM Logger+,
    | WSJT-X/JTDX/JS8Call/Subspace Edition, UDP ADIF, N3FJP, and fldigi
    | Field Day listeners itself. Turn it off on hosted installs, where those ports can't be
    | told apart by club: logging programs then reach the server only
    | through Field Day Commander Relay. ADIF file import is not affected.
    |
    */

    'enabled' => (bool) env('EXTERNAL_LOGGERS_ENABLED', true),

];
