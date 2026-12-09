<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <ckoval7@gmail.com>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Enums\GotaCertificateDesign;
use App\Livewire\Logging\LoggingInterface;
use App\Livewire\Reports\ReportsIndex;
use App\Models\Contact;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\EventType;
use App\Models\OperatingSession;
use App\Models\Section;
use App\Models\Setting;
use App\Models\Station;
use App\Models\User;
use App\Notifications\GotaCertificateMail;
use App\Services\GotaCertificateService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function () {
    DB::table('system_config')->insert([
        'key' => 'setup_completed',
        'value' => 'true',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Permission::firstOrCreate(['name' => 'view-reports']);

    $this->user = User::factory()->create();
    $this->user->givePermissionTo('view-reports');

    $this->ct = Section::factory()->create(['code' => 'CT', 'name' => 'Connecticut']);
    $this->oh = Section::factory()->create(['code' => 'OH', 'name' => 'Ohio']);
    $this->wwa = Section::factory()->create(['code' => 'WWA', 'name' => 'Western Washington']);

    $this->event = Event::factory()->create([
        'name' => 'Field Day 2026',
        'start_time' => now()->subHours(12),
        'end_time' => now()->addHours(12),
    ]);

    $this->config = EventConfiguration::factory()->create([
        'event_id' => $this->event->id,
        'callsign' => 'W1AW',
        'club_name' => 'Anytown ARC',
        'section_id' => $this->ct->id,
        'has_gota_station' => true,
        'gota_callsign' => 'W1AW/G',
        'latitude' => 41.71,
        'longitude' => -72.73,
        'grid_square' => null,
    ]);

    $this->gotaContact = fn (array $attributes) => Contact::factory()->gota()->create([
        'event_configuration_id' => $this->config->id,
        'gota_operator_first_name' => 'Maya',
        'gota_operator_last_name' => 'Chen',
        'gota_operator_callsign' => null,
        ...$attributes,
    ]);
});

describe('certificate stats', function () {
    test('reports the first station worked and the farthest contact', function () {
        ($this->gotaContact)(['callsign' => 'K8OH', 'section_id' => $this->oh->id, 'qso_time' => now()->subHours(3)]);
        ($this->gotaContact)(['callsign' => 'W1CT', 'section_id' => $this->ct->id, 'qso_time' => now()->subHours(5)]);
        ($this->gotaContact)(['callsign' => 'N7WA', 'section_id' => $this->wwa->id, 'qso_time' => now()->subHours(1)]);

        $certificates = app(GotaCertificateService::class)->certificates($this->config);

        expect($certificates)->toHaveCount(1);

        $certificate = $certificates[0];

        expect($certificate['name'])->toBe('Maya Chen')
            ->and($certificate['contact_count'])->toBe(3)
            ->and($certificate['first_contact']['callsign'])->toBe('W1CT')
            ->and($certificate['first_contact']['location'])->toBe('Connecticut')
            ->and($certificate['farthest']['callsign'])->toBe('N7WA')
            ->and($certificate['farthest']['location'])->toBe('Western Washington')
            ->and($certificate['farthest']['miles'])->toBeGreaterThan(2300)->toBeLessThan(2600)
            ->and($certificate)->not->toHaveKeys(['places_count', 'fun_stat']);
    });

    test('adds the state to sections named without it', function () {
        $scv = Section::factory()->create(['code' => 'SCV', 'name' => 'Santa Clara Valley']);
        ($this->gotaContact)(['callsign' => 'K6SCV', 'section_id' => $scv->id, 'qso_time' => now()->subHours(3)]);
        ($this->gotaContact)(['callsign' => 'K8OH', 'section_id' => $this->oh->id, 'qso_time' => now()->subHours(1)]);

        $certificate = app(GotaCertificateService::class)->certificates($this->config)[0];

        expect($certificate['first_contact']['location'])->toBe('Santa Clara Valley, California')
            ->and($certificate['farthest']['location'])->toBe('Santa Clara Valley, California');
    });

    test('uses a logged grid square over the section centre', function () {
        ($this->gotaContact)(['callsign' => 'K8OH', 'section_id' => $this->oh->id, 'grid_square' => 'CN87']);

        $certificate = app(GotaCertificateService::class)->certificates($this->config)[0];

        expect($certificate['farthest']['miles'])->toBeGreaterThan(2300);
    });

    test('falls back to the station grid square when it has no coordinates', function () {
        $this->config->update(['latitude' => null, 'longitude' => null, 'grid_square' => 'FN31']);
        ($this->gotaContact)(['section_id' => $this->oh->id]);

        $certificate = app(GotaCertificateService::class)->certificates($this->config)[0];

        expect($certificate['farthest']['miles'])->toBeGreaterThan(400)->toBeLessThan(600);
    });

    test('leaves out the farthest contact when the station location is unknown', function () {
        $this->config->update(['latitude' => null, 'longitude' => null, 'grid_square' => null]);
        ($this->gotaContact)(['section_id' => $this->oh->id]);

        $certificate = app(GotaCertificateService::class)->certificates($this->config)[0];

        expect($certificate['farthest'])->toBeNull()
            ->and($certificate['contact_count'])->toBe(1);
    });

    test('gives each operator their own certificate and skips dupes and regular contacts', function () {
        ($this->gotaContact)([]);
        ($this->gotaContact)(['gota_operator_first_name' => 'Sam', 'gota_operator_last_name' => 'Ortiz']);
        ($this->gotaContact)(['gota_operator_first_name' => 'Ana', 'gota_operator_last_name' => 'Ruiz', 'is_duplicate' => true]);
        Contact::factory()->create(['event_configuration_id' => $this->config->id]);

        $service = app(GotaCertificateService::class);
        $operators = $service->operators($this->config);

        expect(array_column($operators, 'name'))->toBe(['Maya Chen', 'Sam Ortiz'])
            ->and($service->certificates($this->config, $operators[1]['key']))
            ->toHaveCount(1)
            ->sequence(fn ($certificate) => $certificate->name->toBe('Sam Ortiz'));
    });

    test('names a linked GOTA operator from their account', function () {
        $operator = User::factory()->create(['first_name' => 'Lee', 'last_name' => 'Park', 'call_sign' => 'KD2ABC']);
        ($this->gotaContact)(['gota_operator_user_id' => $operator->id, 'gota_operator_first_name' => null, 'gota_operator_last_name' => null]);

        $certificate = app(GotaCertificateService::class)->certificates($this->config)[0];

        expect($certificate['name'])->toBe('Lee Park')
            ->and($certificate['callsign'])->toBe('KD2ABC');
    });
});

describe('certificate PDF', function () {
    test('requires the view-reports permission', function () {
        ($this->gotaContact)([]);

        $this->actingAs(User::factory()->create())
            ->get(route('reports.gota-certificates'))
            ->assertForbidden();
    });

    test('returns 404 when nobody operated GOTA', function () {
        $this->actingAs($this->user)
            ->get(route('reports.gota-certificates'))
            ->assertNotFound();
    });

    test('streams a landscape PDF inline', function () {
        ($this->gotaContact)(['section_id' => $this->oh->id]);

        $response = $this->actingAs($this->user)
            ->get(route('reports.gota-certificates'))
            ->assertSuccessful()
            ->assertHeader('Content-Type', 'application/pdf');

        expect($response->headers->get('Content-Disposition'))
            ->toContain('inline')
            ->toContain('w1aw-'.$this->event->start_time->year.'-gota-certificates.pdf');

        // Fonts are subset and the artwork is one JPEG, so the file is small
        // enough to share from a phone.
        expect(strlen($response->getContent()))->toBeLessThan(900_000);
    });

    test('names a single certificate after its operator', function () {
        ($this->gotaContact)([]);

        $response = $this->actingAs($this->user)
            ->get(route('reports.gota-certificates', ['operator' => 'name-maya chen']))
            ->assertSuccessful();

        expect($response->headers->get('Content-Disposition'))->toContain('gota-certificate-maya-chen.pdf');
    });

    test('puts the club logo from Site Branding in the logo box', function () {
        Storage::fake('public');
        $image = imagecreatetruecolor(400, 200);
        ob_start();
        imagepng($image);
        Storage::disk('public')->put('branding/logo.png', ob_get_clean());
        Setting::set('site_logo_path', 'branding/logo.png');

        $logo = app(GotaCertificateService::class)->eventDetails($this->config)['logo'];

        expect($logo['src'])->toStartWith('data:image/png;base64,')
            ->and($logo['width'])->toBe(140)
            ->and($logo['height'])->toBe(70);

        ($this->gotaContact)([]);
        $service = app(GotaCertificateService::class);
        $html = view('reports.gota-certificate-pdf', [
            'certificates' => $service->certificates($this->config),
            ...$service->eventDetails($this->config),
        ])->render();

        expect($html)->toContain('class="logo"')->toContain('width="140" height="70"');
    });

    test('shows the farthest section, the contact count and a line to sign', function () {
        ($this->gotaContact)(['callsign' => 'W1CT', 'section_id' => $this->ct->id, 'qso_time' => now()->subHour()]);
        ($this->gotaContact)(['callsign' => 'N7WA', 'section_id' => $this->wwa->id]);
        $service = app(GotaCertificateService::class);

        $html = view('reports.gota-certificate-pdf', [
            'certificates' => $service->certificates($this->config),
            ...$service->eventDetails($this->config),
        ])->render();

        expect($html)->toContain('Western Washington')
            ->toContain('Farthest contact')
            ->toContain('2 radio contacts from W1AW/G')
            ->toContain('Presented by');
    });

    test('leaves off the farthest card for a single contact', function () {
        ($this->gotaContact)(['section_id' => $this->wwa->id]);
        $service = app(GotaCertificateService::class);

        $html = view('reports.gota-certificate-pdf', [
            'certificates' => $service->certificates($this->config),
            ...$service->eventDetails($this->config),
        ])->render();

        expect($html)->not->toContain('Farthest contact');
    });

    test('falls back to the Field Day Commander logo when no club logo is set', function () {
        ($this->gotaContact)([]);
        $service = app(GotaCertificateService::class);
        $logo = $service->eventDetails($this->config)['logo'];

        // public/images/logo.png is 256x146, fitted to the 140x115 box.
        expect($logo['src'])->toBe('data:image/png;base64,'.base64_encode(file_get_contents(public_path('images/logo.png'))))
            ->and($logo['width'])->toBe(140)
            ->and($logo['height'])->toBe(80);

        $html = view('reports.gota-certificate-pdf', [
            'certificates' => $service->certificates($this->config),
            ...$service->eventDetails($this->config),
        ])->render();

        expect($html)->toContain('class="logo"')->toContain('width="140" height="80"');
    });

    test('falls back to the Field Day Commander logo when the club logo file is gone', function () {
        Setting::set('site_logo_path', 'branding/missing.png');

        $logo = app(GotaCertificateService::class)->eventDetails($this->config)['logo'];

        expect($logo['src'])->toBe('data:image/png;base64,'.base64_encode(file_get_contents(public_path('images/logo.png'))));
    });

    test('falls back to the Field Day Commander logo when the club logo is not a PNG or JPEG', function () {
        Storage::fake('public');
        Storage::disk('public')->put('branding/logo.gif', 'GIF89a not really');
        Setting::set('site_logo_path', 'branding/logo.gif');

        $logo = app(GotaCertificateService::class)->eventDetails($this->config)['logo'];

        expect($logo['src'])->toStartWith('data:image/png;base64,')
            ->and($logo['width'])->toBe(140);
    });

    test('prints one page per operator with their name', function () {
        ($this->gotaContact)(['section_id' => $this->oh->id]);
        ($this->gotaContact)(['gota_operator_first_name' => 'Sam', 'gota_operator_last_name' => 'Ortiz', 'section_id' => null]);

        $service = app(GotaCertificateService::class);
        $data = ['certificates' => $service->certificates($this->config), ...$service->eventDetails($this->config)];

        $html = view('reports.gota-certificate-pdf', $data)->render();

        expect($html)->toContain('Maya Chen')->toContain('Sam Ortiz');

        $pdf = Pdf::loadView('reports.gota-certificate-pdf', $data)->setPaper('letter', 'landscape');
        $pdf->render();

        // The artwork fills each page exactly, with no blank page after it.
        expect($pdf->getDomPDF()->getCanvas()->get_page_count())->toBe(2);
    });

    test('uses the design chosen in Site Branding', function () {
        ($this->gotaContact)([]);
        $service = app(GotaCertificateService::class);

        expect($service->eventDetails($this->config)['background'])->toEndWith('gota-radio-shack.jpg');

        Setting::set(GotaCertificateDesign::SETTING_KEY, 'patriotic');
        Setting::clearCache();
        $details = $service->eventDetails($this->config);

        expect($details['design'])->toBe('patriotic')
            ->and($details['background'])->toBe(public_path('images/certificates/gota-patriotic.jpg'))
            ->and(view('reports.gota-certificate-pdf', ['certificates' => $service->certificates($this->config), ...$details])->render())
            ->toContain('Awarded to:');
    });

    test('ships artwork for every design', function (GotaCertificateDesign $design) {
        expect(file_exists($design->backgroundPath()))->toBeTrue()
            ->and(getimagesize($design->backgroundPath()))->toMatchArray([0 => 3300, 1 => 2550, 'mime' => 'image/jpeg'])
            ->and(file_exists(public_path("images/certificates/gota-{$design->value}-preview.jpg")))->toBeTrue();
    })->with(GotaCertificateDesign::cases());

    test('previews another design from Reports', function () {
        ($this->gotaContact)([]);

        $this->actingAs($this->user)
            ->get(route('reports.gota-certificates', ['design' => 'woodland']))
            ->assertSuccessful()
            ->assertHeader('Content-Type', 'application/pdf');
    });
});

describe('outside Field Day', function () {
    beforeEach(function () {
        $wfd = EventType::firstOrCreate(['code' => 'WFD'], ['name' => 'Winter Field Day', 'description' => 'Winter Field Day', 'is_active' => true]);
        $this->event->update(['event_type_id' => $wfd->id]);
        $this->config->refresh();
        ($this->gotaContact)([]);
    });

    test('offers no certificates', function () {
        $service = app(GotaCertificateService::class);

        expect($service->operators($this->config))->toBe([])
            ->and($service->contactCount($this->config, null, 'Maya', 'Chen'))->toBe(0);

        $this->actingAs($this->user)
            ->get(route('reports.gota-certificates'))
            ->assertNotFound();
    });
});

describe('reports page', function () {
    test('lists GOTA operators with a share button for each certificate', function () {
        ($this->gotaContact)([]);

        $this->actingAs($this->user);

        Livewire::test(ReportsIndex::class)
            ->assertSee('GOTA Certificates')
            ->assertSee('Maya Chen')
            ->assertSeeHtml('$wire.gotaCertificateShare(')
            ->assertSeeHtml('x-data="gotaCertificate"');
    });

    test('shares one operator\'s certificate', function () {
        ($this->gotaContact)([]);
        ($this->gotaContact)(['gota_operator_first_name' => 'Sam', 'gota_operator_last_name' => 'Ortiz']);

        $this->actingAs($this->user);

        $share = Livewire::test(ReportsIndex::class)->instance()->gotaCertificateShare('name-sam ortiz');

        expect($share['url'])->toBe(route('reports.gota-certificates', ['operator' => 'name-sam ortiz']))
            ->and($share['operator'])->toBe('name-sam ortiz')
            ->and($share['name'])->toBe('Sam Ortiz')
            ->and($share['filename'])->toEndWith('gota-certificate-sam-ortiz.pdf')
            ->and($share['body'])->toStartWith('Hi Sam,')->toContain('1 radio contact from W1AW/G')
            ->and(Livewire::test(ReportsIndex::class)->instance()->gotaCertificateShare('name-nobody'))->toBeNull();
    });

    test('emails one operator\'s certificate', function () {
        ($this->gotaContact)(['section_id' => $this->oh->id]);
        config(['mail.default' => 'smtp']);
        Notification::fake();

        $this->actingAs($this->user);
        $reports = Livewire::test(ReportsIndex::class)->instance();

        expect($reports->emailGotaCertificate('maya@example.com', 'name-maya chen'))
            ->toBe(['ok' => true, 'message' => 'Certificate sent to maya@example.com.'])
            ->and($reports->emailGotaCertificate('maya@example.com', 'name-nobody')['ok'])->toBeFalse();

        Notification::assertSentOnDemandTimes(GotaCertificateMail::class, 1);
        Notification::assertSentOnDemand(GotaCertificateMail::class, fn (GotaCertificateMail $mail, array $channels, AnonymousNotifiable $notifiable) => $notifiable->routes['mail'] === 'maya@example.com'
            && $mail->message['greeting'] === 'Hi Maya,'
            && str_ends_with($mail->filename, 'gota-certificate-maya-chen.pdf'));
    });

    test('refuses to share or email without the reports permission', function () {
        ($this->gotaContact)([]);
        config(['mail.default' => 'smtp']);
        Notification::fake();

        $this->actingAs($this->user);
        $reports = Livewire::test(ReportsIndex::class)->instance();
        $this->actingAs(User::factory()->create());

        expect(fn () => $reports->gotaCertificateShare('name-maya chen'))->toThrow(AuthorizationException::class)
            ->and(fn () => $reports->emailGotaCertificate('maya@example.com', 'name-maya chen'))->toThrow(AuthorizationException::class);
        Notification::assertNothingSent();
    });

    test('hides the section when nobody operated GOTA', function () {
        $this->actingAs($this->user);

        Livewire::test(ReportsIndex::class)->assertDontSee('GOTA Certificates');
    });
});

describe('GOTA logging screen', function () {
    beforeEach(function () {
        Permission::firstOrCreate(['name' => 'log-contacts']);
        $this->operator = User::factory()->create();
        $this->operator->givePermissionTo('log-contacts');

        $station = Station::factory()->gota()->create(['event_configuration_id' => $this->config->id]);
        $this->session = OperatingSession::factory()->active()->create([
            'station_id' => $station->id,
            'operator_user_id' => $this->operator->id,
        ]);
    });

    test('opens the certificate for the operator at the radio', function () {
        ($this->gotaContact)(['section_id' => $this->oh->id]);

        $response = $this->actingAs($this->operator)
            ->get(route('logging.gota-certificate', ['operatingSession' => $this->session, 'operator' => 'name-maya chen']))
            ->assertSuccessful()
            ->assertHeader('Content-Type', 'application/pdf');

        expect($response->headers->get('Content-Disposition'))->toContain('gota-certificate-maya-chen.pdf');
    });

    test('refuses someone else\'s session', function () {
        ($this->gotaContact)([]);
        $other = User::factory()->create();
        $other->givePermissionTo('log-contacts');

        $this->actingAs($other)
            ->get(route('logging.gota-certificate', ['operatingSession' => $this->session, 'operator' => 'name-maya chen']))
            ->assertForbidden();
    });

    test('returns 404 for a station that is not GOTA', function () {
        ($this->gotaContact)([]);
        $this->session->station->update(['is_gota' => false]);

        $this->actingAs($this->operator)
            ->get(route('logging.gota-certificate', ['operatingSession' => $this->session, 'operator' => 'name-maya chen']))
            ->assertNotFound();
    });

    test('offers the certificate once the operator has a contact', function () {
        $this->actingAs($this->operator);

        $component = Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
            ->set('gotaOperatorFirstName', 'Maya')
            ->set('gotaOperatorLastName', 'Chen')
            ->assertDontSeeHtml('gotaCertificateShare()');

        ($this->gotaContact)(['gota_operator_first_name' => 'maya ', 'gota_operator_last_name' => 'CHEN']);
        unset($component->instance()->gotaOperatorContactCount);

        $component->set('gotaOperatorLastName', 'Chen ')
            ->assertSeeHtml('gotaCertificateShare()')
            ->assertSeeHtml('x-data="gotaCertificate"');

        $share = $component->instance()->gotaCertificateShare();

        expect($share['url'])->toBe(route('logging.gota-certificate', ['operatingSession' => $this->session, 'operator' => 'name-maya chen']))
            ->and($share['filename'])->toEndWith('gota-certificate-maya-chen.pdf')
            ->and($share['subject'])->toContain('Anytown ARC')
            ->and($share['body'])->toStartWith('Hi Maya,')->toContain('1 radio contact from W1AW/G')
            ->and($share['can_email'])->toBeFalse();
    });
});

describe('emailing a certificate', function () {
    beforeEach(function () {
        Permission::firstOrCreate(['name' => 'log-contacts']);
        $this->operator = User::factory()->create();
        $this->operator->givePermissionTo('log-contacts');

        $station = Station::factory()->gota()->create(['event_configuration_id' => $this->config->id]);
        $this->session = OperatingSession::factory()->active()->create([
            'station_id' => $station->id,
            'operator_user_id' => $this->operator->id,
        ]);
        ($this->gotaContact)(['section_id' => $this->oh->id]);

        config(['mail.default' => 'smtp']);
        Setting::set('contact_email', 'club@example.org');
        Notification::fake();

        $this->actingAs($this->operator);
        $this->screen = fn () => Livewire::test(LoggingInterface::class, ['operatingSession' => $this->session])
            ->set('gotaOperatorFirstName', 'Maya')
            ->set('gotaOperatorLastName', 'Chen');
    });

    test('sends the PDF to the address typed in', function () {
        $result = ($this->screen)()->instance()->emailGotaCertificate(' maya@example.com ');

        expect($result)->toBe(['ok' => true, 'message' => 'Certificate sent to maya@example.com.']);

        Notification::assertSentOnDemand(GotaCertificateMail::class, function (GotaCertificateMail $mail, array $channels, AnonymousNotifiable $notifiable) {
            $message = $mail->toMail($notifiable);

            return $notifiable->routes['mail'] === 'maya@example.com'
                && str_starts_with($mail->pdf, '%PDF')
                && str_ends_with($mail->filename, 'gota-certificate-maya-chen.pdf')
                && $message->subject === 'Your radio certificate from Anytown ARC'
                && $message->greeting === 'Hi Maya,'
                && $message->replyTo === [['club@example.org', 'Anytown ARC']]
                && count($message->rawAttachments) === 1;
        });
    });

    test('offers Send only when the server can send mail', function () {
        expect(($this->screen)()->instance()->gotaCertificateShare()['can_email'])->toBeTrue();

        config(['mail.default' => 'log']);

        expect(($this->screen)()->instance()->gotaCertificateShare()['can_email'])->toBeFalse()
            ->and(($this->screen)()->instance()->emailGotaCertificate('maya@example.com')['ok'])->toBeFalse();

        Notification::assertNothingSent();
    });

    test('rejects an invalid address', function () {
        expect(($this->screen)()->instance()->emailGotaCertificate('not an email'))
            ->toBe(['ok' => false, 'message' => 'Enter a valid email address.']);

        Notification::assertNothingSent();
    });

    test('limits how many emails one operator can send', function () {
        RateLimiter::clear('gota-certificate-mail:'.$this->operator->id);
        $screen = ($this->screen)()->instance();

        foreach (range(1, 10) as $ignored) {
            expect($screen->emailGotaCertificate('maya@example.com')['ok'])->toBeTrue();
        }

        expect($screen->emailGotaCertificate('maya@example.com')['ok'])->toBeFalse();
    });

    test('refuses someone else\'s session', function () {
        $screen = ($this->screen)()->instance();
        $this->actingAs(User::factory()->create());

        expect(fn () => $screen->emailGotaCertificate('maya@example.com'))->toThrow(HttpException::class);
        Notification::assertNothingSent();
    });

    test('shows a send button in the dialog', function () {
        ($this->screen)()->assertSeeHtml('x-on:click="send()"')->assertSeeHtml('enterkeyhint="send"');
    });
});
