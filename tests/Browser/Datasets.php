<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * Datasets shared by every browser test. Pest loads this file for each test
 * process, so parallel runs see them too.
 */

dataset('viewports', [
    'phone 360' => [360, 740, true],
    'tablet 810' => [810, 1080, true],
    'tablet 1024' => [1024, 768, true],
    'desktop 1280' => [1280, 800, false],
]);
