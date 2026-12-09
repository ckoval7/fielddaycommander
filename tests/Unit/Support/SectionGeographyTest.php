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
