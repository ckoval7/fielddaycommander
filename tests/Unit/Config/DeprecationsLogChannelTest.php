<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Under Octane each request copies the config before Laravel adds the
 * deprecations channel at boot, so it has to be defined in config itself.
 */
test('the deprecations log channel is defined in config', function () {
    $config = require __DIR__.'/../../../config/logging.php';

    expect($config['channels'])->toHaveKey('deprecations')
        ->and($config['channels']['deprecations']['driver'])->toBe('stack');
});
