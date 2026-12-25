<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use Symfony\Component\Yaml\Yaml;

/*
 * fldigi connects to the port the admin UI shows, 20001 by default, so
 * Docker and Helm have to publish it.
 */

test('docker publishes the fldigi Field Day server port over TCP', function () {
    expect(file_get_contents(base_path('docker-compose.yml')))->toContain('"${FDSERVER_PORT:-20001}:${FDSERVER_PORT:-20001}/tcp"')
        ->and(file_get_contents(base_path('docker/setup.sh')))->toContain('# set_env "FDSERVER_PORT" "20001"');
});

test('helm publishes the fldigi Field Day server port as a hostPort', function () {
    $values = Yaml::parseFile(base_path('charts/fd-commander/values.yaml'))['externalLoggers'];

    expect($values['fdserver'])->toBe(['enabled' => true, 'port' => 20001])
        ->and($values['extraFdserverPorts'])->toBe([])
        ->and(file_get_contents(base_path('charts/fd-commander/templates/deployment.yaml')))
        ->toContain('hostPort: {{ .Values.externalLoggers.fdserver.port }}')
        ->and(file_get_contents(base_path('charts/fd-commander/templates/configmap.yaml')))
        ->toContain('FDSERVER_PORT: {{ .Values.externalLoggers.fdserver.port | quote }}');
});
