<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <ckoval7@gmail.com>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Support\SectionGeography;

it('finds the centre of a four or six character grid square', function () {
    expect(SectionGeography::gridPoint('FN31'))->toBe([41.5, -73.0])
        ->and(SectionGeography::gridPoint('fn31pr'))->sequence(
            fn ($lat) => $lat->toEqualWithDelta(41.729, 0.01),
            fn ($lon) => $lon->toEqualWithDelta(-72.708, 0.01),
        );
});

it('rejects malformed grid squares', function (?string $grid) {
    expect(SectionGeography::gridPoint($grid))->toBeNull();
})->with([null, '', 'ZZ99', 'FN3', 'FN31p']);

it('finds the grid square for a point', function (float $lat, float $lon, string $grid) {
    expect(SectionGeography::gridFromPoint($lat, $lon))->toBe($grid);
})->with([
    'W1AW, Newington CT' => [41.714775, -72.727260, 'FN31pr'],
    'Denver' => [39.7392, -104.9903, 'DM79mr'],
    'Sydney' => [-33.8688, 151.2093, 'QF56od'],
    'south-west corner' => [-90.0, -180.0, 'AA00aa'],
    'north pole on the antimeridian' => [90.0, 180.0, 'RR99xx'],
    'on a square boundary' => [41.0, -74.0, 'FN31aa'],
]);

it('gives back the grid it started from via the centre point', function (string $grid) {
    [$lat, $lon] = SectionGeography::gridPoint($grid);

    expect(SectionGeography::gridFromPoint($lat, $lon))->toBe($grid);
})->with(['FN31pr', 'DM79mr', 'AA00aa', 'RR99xx', 'JO65ha', 'PM95vq']);

it('has no grid for a missing or impossible point', function (?float $lat, ?float $lon) {
    expect(SectionGeography::gridFromPoint($lat, $lon))->toBeNull();
})->with([[null, -72.7], [41.7, null], [90.1, 0.0], [0.0, -180.5]]);

it('places every section except DX', function () {
    expect(SectionGeography::point('OH'))->not->toBeNull()
        ->and(SectionGeography::point('wwa'))->not->toBeNull()
        ->and(SectionGeography::point('DX'))->toBeNull()
        ->and(SectionGeography::point(null))->toBeNull();
});

it('measures great-circle distance in miles', function () {
    // Newington, CT to Seattle, WA is about 2,450 miles.
    $miles = SectionGeography::miles([41.71, -72.73], [47.61, -122.33]);

    expect($miles)->toEqualWithDelta(2450, 25)
        ->and(SectionGeography::miles([41.71, -72.73], [41.71, -72.73]))->toEqual(0.0);
});

it('adds the state or province when the section name leaves it out', function () {
    expect(SectionGeography::placeName('SCV', 'Santa Clara Valley'))->toBe('Santa Clara Valley, California')
        ->and(SectionGeography::placeName('nli', 'New York City-Long Island'))->toBe('New York City-Long Island')
        ->and(SectionGeography::placeName('PAC', 'Pacific'))->toBe('Pacific, Hawaii')
        ->and(SectionGeography::placeName('GH', 'Golden Horseshoe'))->toBe('Golden Horseshoe, Ontario')
        ->and(SectionGeography::placeName('WPA', 'Western Pennsylvania'))->toBe('Western Pennsylvania')
        ->and(SectionGeography::placeName('OH', 'Ohio'))->toBe('Ohio')
        ->and(SectionGeography::placeName('DX', 'DX (International)'))->toBe('DX (International)')
        ->and(SectionGeography::placeName('SCV', null))->toBeNull();
});
