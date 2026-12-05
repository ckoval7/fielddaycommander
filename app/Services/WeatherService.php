<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Events\WeatherAlertChanged;
use App\Models\EventConfiguration;
use App\Models\Setting;
use App\Support\GeoJsonGeometry;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WeatherService
{
    protected const ALLOWED_NWS_EVENTS = [
        'Tornado Warning',
        'Tornado Watch',
        'Severe Thunderstorm Warning',
        'Severe Thunderstorm Watch',
        'Flash Flood Warning',
        'Flash Flood Watch',
        'High Wind Warning',
        'High Wind Advisory',
        'Extreme Wind Warning',
        'Special Weather Statement',
        'Hurricane Warning',
        'Hurricane Watch',
        'Tropical Storm Warning',
        'Tropical Storm Watch',
        'Ice Storm Warning',
    ];

    protected const MANUAL_ALERT_EVENT = 'Local Alert';

    /** @return list<string> */
    public function allowedNwsEvents(): array
    {
        return self::ALLOWED_NWS_EVENTS;
    }

    public function __construct(
        protected readonly EventContextService $eventContextService,
    ) {}

    /**
     * Cache store holding weather data.
     *
     * Demo sessions all share one location and one scheduler-fetched feed, so
     * in demo mode this bypasses the per-session cache scope.
     */
    public function cacheStore(): Repository
    {
        return Cache::store(config('demo.enabled') ? config('demo.shared_cache_store') : null);
    }

    /**
     * The configuration whose location the weather is for. Linked events at
     * one site share one forecast, so this is the site's primary event's
     * configuration, falling back to the context event's own when the
     * primary has no location set.
     */
    public function locationConfiguration(): ?EventConfiguration
    {
        $event = $this->eventContextService->getContextEvent();
        $siteConfig = $event?->siteEvent()->eventConfiguration;

        if ($siteConfig !== null && $this->hasWeatherLocation($siteConfig)) {
            return $siteConfig;
        }

        return $event?->eventConfiguration ?? $siteConfig;
    }

    /**
     * @return array{lat: float, lon: float, state: string}|null
     */
    public function getActiveEventCoordinates(): ?array
    {
        if (config('demo.enabled')) {
            return [
                'lat' => (float) config('demo.weather.latitude'),
                'lon' => (float) config('demo.weather.longitude'),
                'state' => (string) config('demo.weather.state'),
            ];
        }

        $config = $this->locationConfiguration();

        if (! $config || ! $this->hasWeatherLocation($config)) {
            return null;
        }

        return [
            'lat' => (float) $config->latitude,
            'lon' => (float) $config->longitude,
            'state' => $config->state,
        ];
    }

    private function hasWeatherLocation(EventConfiguration $config): bool
    {
        return $config->has_location && (bool) $config->state;
    }

    /**
     * Reads the location Open-Meteo resolved on its last successful fetch.
     *
     * Open-Meteo snaps to its nearest grid point, so the returned lat/lon may
     * differ slightly from the coordinates we submitted.
     *
     * @return array{lat: float, lon: float, elevation: float|null, timezone: string|null, timezone_abbreviation: string|null}|null
     */
    public function getResolvedOpenMeteoLocation(): ?array
    {
        $forecast = Setting::get('weather.forecast');

        if (! is_array($forecast) || ! isset($forecast['latitude'], $forecast['longitude'])) {
            return null;
        }

        return [
            'lat' => (float) $forecast['latitude'],
            'lon' => (float) $forecast['longitude'],
            'elevation' => isset($forecast['elevation']) ? (float) $forecast['elevation'] : null,
            'timezone' => $forecast['timezone'] ?? null,
            'timezone_abbreviation' => $forecast['timezone_abbreviation'] ?? null,
        ];
    }

    /**
     * Reads the location NWS resolved for the active event's coordinates.
     *
     * Pulls zone/county from the per-coordinate points cache (populated by
     * {@see checkAlerts()}) and city/state from the `weather.location` setting
     * (populated by {@see requestNwsPoints()}).
     *
     * @return array{zone: string, county: string, city: ?string, state: ?string}|null
     */
    public function getResolvedNwsLocation(): ?array
    {
        $coords = $this->getActiveEventCoordinates();

        if ($coords === null) {
            return null;
        }

        $lat = round($coords['lat'], 4);
        $lon = round($coords['lon'], 4);
        $cacheKey = "weather.nws_points.{$lat},{$lon}";

        $points = $this->cacheStore()->get($cacheKey);

        if (! is_array($points) || empty($points['zone']) || empty($points['county'])) {
            return null;
        }

        $location = Setting::get('weather.location', []);

        return [
            'zone' => $points['zone'],
            'county' => $points['county'],
            'city' => $location['city'] ?? null,
            'state' => $location['state'] ?? null,
        ];
    }

    public function fetchForecast(float $lat, float $lon): void
    {
        if (! $this->isOpenMeteoEnabled()) {
            return;
        }

        try {
            $units = Setting::get('weather.units', 'imperial');

            $response = Http::get('https://api.open-meteo.com/v1/forecast', [
                'latitude' => $lat,
                'longitude' => $lon,
                'current' => 'temperature_2m,wind_speed_10m,wind_gusts_10m,precipitation,weather_code,is_day',
                'hourly' => 'temperature_2m,precipitation_probability,rain,wind_speed_10m,wind_gusts_10m,weather_code,cape',
                'daily' => 'temperature_2m_max,temperature_2m_min,precipitation_sum,precipitation_probability_max,wind_speed_10m_max,wind_gusts_10m_max,weather_code',
                'temperature_unit' => $units === 'metric' ? 'celsius' : 'fahrenheit',
                'wind_speed_unit' => $units === 'metric' ? 'kmh' : 'mph',
                'timezone' => 'auto',
                'forecast_days' => 4,
                'forecast_hours' => 12,
            ]);

            if (! $response->successful()) {
                Log::warning('Open-Meteo API error', ['status' => $response->status()]);
                $this->cacheStore()->put('weather.forecast_status', [
                    'last_attempt' => now()->toIso8601String(),
                    'success' => false,
                    'error' => 'HTTP '.$response->status(),
                ], now()->addHours(2));

                return;
            }

            if (config('demo.enabled')) {
                $ttl = now()->addMinutes((int) config('demo.weather.cache_ttl_minutes', 30));
                $this->cacheStore()->put('weather:demo:forecast', $response->json(), $ttl);
                $this->cacheStore()->put('weather:demo:last_fetch', now()->toIso8601String(), $ttl);
            } else {
                Setting::set('weather.forecast', $response->json());
                Setting::set('weather.last_fetch', now()->toIso8601String());
            }
            $this->cacheStore()->put('weather.forecast_status', [
                'last_attempt' => now()->toIso8601String(),
                'success' => true,
                'error' => null,
            ], now()->addHours(2));
        } catch (\Throwable $e) {
            Log::error('Failed to fetch weather forecast', ['error' => $e->getMessage()]);
            $this->cacheStore()->put('weather.forecast_status', [
                'last_attempt' => now()->toIso8601String(),
                'success' => false,
                'error' => $e->getMessage(),
            ], now()->addHours(2));
        }
    }

    public function checkAlerts(float $lat, float $lon): void
    {
        if (! $this->isNwsEnabled()) {
            return;
        }

        try {
            $lat = round($lat, 4);
            $lon = round($lon, 4);

            $points = $this->fetchNwsPoints($lat, $lon);

            if ($points === null) {
                $this->cacheStore()->put('weather.alerts_status', [
                    'last_attempt' => now()->toIso8601String(),
                    'success' => false,
                    'error' => 'Failed to resolve NWS zone/county for coordinates',
                ], now()->addHours(2));

                return;
            }

            $email = Setting::get('contact_email') ?? 'admin@fielddaycommander.org';
            $response = Http::withHeaders([
                'User-Agent' => '('.config('app.name').', '.config('app.url').'; '.$email.')',
                'Accept' => 'application/geo+json',
            ])->get('https://api.weather.gov/alerts/active', [
                'zone' => $points['county'].','.$points['zone'],
            ]);

            if (! $response->successful()) {
                Log::warning('NWS API error', ['status' => $response->status()]);
                $this->cacheStore()->put('weather.alerts_status', [
                    'last_attempt' => now()->toIso8601String(),
                    'success' => false,
                    'error' => 'HTTP '.$response->status(),
                ], now()->addHours(2));

                return;
            }

            $alerts = collect($response->json('features', []))
                ->filter(fn ($feature) => in_array(
                    $feature['properties']['event'] ?? '',
                    self::ALLOWED_NWS_EVENTS,
                ))
                ->map(function ($feature) use ($lat, $lon) {
                    $geometry = $feature['geometry'] ?? null;
                    $severityLevel = ($geometry !== null && GeoJsonGeometry::containsPoint($lat, $lon, $geometry))
                        ? 'red'
                        : 'yellow';

                    return [
                        'event' => $feature['properties']['event'],
                        'headline' => $feature['properties']['headline'],
                        'description' => $feature['properties']['description'],
                        'severity' => $feature['properties']['severity'],
                        'expires' => $feature['properties']['expires'],
                        'severity_level' => $severityLevel,
                    ];
                })
                ->values()
                ->all();

            if (config('demo.enabled')) {
                $this->storeSharedDemoAlerts($alerts);
            } else {
                $this->storeAlerts([...$this->currentManualAlerts(), ...$alerts], manual: false);
            }

            $this->cacheStore()->put('weather.alerts_status', [
                'last_attempt' => now()->toIso8601String(),
                'success' => true,
                'error' => null,
            ], now()->addHours(2));
        } catch (\Throwable $e) {
            Log::error('Failed to check NWS alerts', ['error' => $e->getMessage()]);
            $this->cacheStore()->put('weather.alerts_status', [
                'last_attempt' => now()->toIso8601String(),
                'success' => false,
                'error' => $e->getMessage(),
            ], now()->addHours(2));
        }
    }

    public function getDisplayData(): array
    {
        $override = Setting::get('weather.manual_override');

        if ($override !== null) {
            return ['manual' => true, 'data' => $override];
        }

        if (config('demo.enabled')) {
            return ['manual' => false, 'data' => $this->cacheStore()->get('weather:demo:forecast', [])];
        }

        return ['manual' => false, 'data' => Setting::get('weather.forecast', [])];
    }

    /**
     * The active local alert stacked above NWS alerts. In demo mode the NWS
     * alerts come from the shared feed rather than the visitor's session.
     *
     * @return list<array<string, mixed>>
     */
    public function getAlerts(): array
    {
        if (config('demo.enabled')) {
            return [...$this->currentManualAlerts(), ...$this->cacheStore()->get('weather:demo:alerts', [])];
        }

        return Setting::get('weather.alerts', []);
    }

    public function getLastFetch(): ?string
    {
        if (config('demo.enabled')) {
            return $this->cacheStore()->get('weather:demo:last_fetch');
        }

        return Setting::get('weather.last_fetch');
    }

    public function setManualOverride(array $data): void
    {
        Setting::set('weather.manual_override', $data);
    }

    public function clearManualOverride(): void
    {
        Setting::set('weather.manual_override', null);
    }

    /**
     * Replaces any active local alert while keeping NWS alerts stacked beneath it.
     */
    public function setManualAlert(string $message, ?string $description = null): void
    {
        $manualAlert = [
            'event' => self::MANUAL_ALERT_EVENT,
            'headline' => $message,
            'description' => $description ?? $message,
            'severity' => 'Severe',
            'expires' => null,
        ];

        $this->storeAlerts([$manualAlert, ...$this->currentNwsAlerts()], manual: true, broadcastUnchanged: true);
    }

    /**
     * Removes the local alert; any active NWS alerts remain.
     */
    public function clearManualAlert(): void
    {
        $this->storeAlerts($this->currentNwsAlerts(), manual: true, broadcastUnchanged: true);
    }

    public function hasManualAlert(): bool
    {
        return $this->currentManualAlerts() !== [];
    }

    public function isOpenMeteoEnabled(): bool
    {
        return (bool) Setting::get('weather.openmeteo_enabled', true);
    }

    public function enableOpenMeteo(): void
    {
        Setting::set('weather.openmeteo_enabled', true);

        $coords = $this->getActiveEventCoordinates();

        if ($coords !== null) {
            $this->fetchForecast($coords['lat'], $coords['lon']);
        }
    }

    public function disableOpenMeteo(): void
    {
        Setting::set('weather.openmeteo_enabled', false);
        Setting::set('weather.forecast', null);
        Setting::set('weather.last_fetch', null);
    }

    public function isWeatherPageVisible(): bool
    {
        return $this->isOpenMeteoEnabled() || Setting::get('weather.manual_override') !== null;
    }

    public function isNwsEnabled(): bool
    {
        return (bool) Setting::get('weather.nws_enabled', true);
    }

    public function enableNws(): void
    {
        Setting::set('weather.nws_enabled', true);
    }

    public function disableNws(): void
    {
        Setting::set('weather.nws_enabled', false);

        $this->storeAlerts($this->currentManualAlerts(), manual: false);
    }

    /**
     * Clear the cached NWS points lookup and stored city/state for the active
     * event. If NWS is enabled and coordinates are available, re-resolves
     * immediately so the UI reflects the fresh result.
     */
    public function clearNwsLocationCache(): void
    {
        $coords = $this->getActiveEventCoordinates();

        if ($coords !== null) {
            $lat = round($coords['lat'], 4);
            $lon = round($coords['lon'], 4);
            $this->cacheStore()->forget("weather.nws_points.{$lat},{$lon}");
        }

        Setting::set('weather.location', null);

        if ($coords !== null && $this->isNwsEnabled()) {
            $this->checkAlerts($coords['lat'], $coords['lon']);
        }
    }

    /**
     * Demo mode keeps NWS alerts in the shared cache so every visitor sees one
     * feed; each visitor's local alert stays in their own session database.
     *
     * @param  list<array<string, mixed>>  $alerts
     */
    private function storeSharedDemoAlerts(array $alerts): void
    {
        $fingerprint = hash('xxh128', json_encode($alerts));
        $ttl = now()->addMinutes((int) config('demo.weather.cache_ttl_minutes', 30));
        $previousFingerprint = $this->cacheStore()->get('weather:demo:alert_fingerprint');

        $this->cacheStore()->put('weather:demo:alerts', $alerts, $ttl);

        if ($fingerprint !== $previousFingerprint) {
            $this->cacheStore()->put('weather:demo:alert_fingerprint', $fingerprint, $ttl);
            try {
                WeatherAlertChanged::dispatch($alerts, count($alerts) > 0, false, shared: true);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Persists the combined alert list and broadcasts when it changed.
     *
     * @param  list<array<string, mixed>>  $alerts
     */
    private function storeAlerts(array $alerts, bool $manual, bool $broadcastUnchanged = false): void
    {
        $fingerprint = hash('xxh128', json_encode($alerts));

        if (! $broadcastUnchanged && $fingerprint === Setting::get('weather.alert_fingerprint')) {
            return;
        }

        $isFirstCheck = Setting::get('weather.alert_fingerprint') === null;

        Setting::set('weather.alerts', $alerts);
        Setting::set('weather.alert_fingerprint', $fingerprint);

        // The first check on a new install has nothing to compare against, so
        // finding no alerts isn't news and nobody is told an alert lifted.
        if ($alerts === [] && $isFirstCheck && ! $broadcastUnchanged) {
            return;
        }

        try {
            WeatherAlertChanged::dispatch($alerts, $alerts !== [], $manual);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function currentManualAlerts(): array
    {
        return collect(Setting::get('weather.alerts', []))
            ->filter(fn (array $alert): bool => ($alert['event'] ?? '') === self::MANUAL_ALERT_EVENT)
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function currentNwsAlerts(): array
    {
        return collect(Setting::get('weather.alerts', []))
            ->reject(fn (array $alert): bool => ($alert['event'] ?? '') === self::MANUAL_ALERT_EVENT)
            ->values()
            ->all();
    }

    /**
     * @return array{zone: string, county: string}|null
     */
    private function fetchNwsPoints(float $lat, float $lon): ?array
    {
        $cacheKey = "weather.nws_points.{$lat},{$lon}";

        $cached = $this->cacheStore()->get($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $points = $this->requestNwsPoints($lat, $lon);

        if ($points !== null) {
            $this->cacheStore()->forever($cacheKey, $points);
        }

        return $points;
    }

    /**
     * @return array{zone: string, county: string}|null
     */
    private function requestNwsPoints(float $lat, float $lon): ?array
    {
        $email = Setting::get('contact_email') ?? 'admin@fielddaycommander.org';
        $response = Http::withHeaders([
            'User-Agent' => '('.config('app.name').', '.config('app.url').'; '.$email.')',
            'Accept' => 'application/geo+json',
        ])->get("https://api.weather.gov/points/{$lat},{$lon}");

        if (! $response->successful()) {
            Log::warning('NWS points API error', ['status' => $response->status(), 'lat' => $lat, 'lon' => $lon]);

            return null;
        }

        $zone = basename($response->json('properties.forecastZone') ?? '');
        $county = basename($response->json('properties.county') ?? '');

        if (! $zone || ! $county) {
            Log::warning('NWS points API returned empty zone or county', ['lat' => $lat, 'lon' => $lon]);

            return null;
        }

        $city = trim((string) $response->json('properties.relativeLocation.properties.city', ''));
        $state = trim((string) $response->json('properties.relativeLocation.properties.state', ''));

        if ($city !== '' && $state !== '') {
            Setting::set('weather.location', ['city' => $city, 'state' => $state]);
        }

        return ['zone' => $zone, 'county' => $county];
    }
}
