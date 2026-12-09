<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <ckoval7@gmail.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Enums\GotaCertificateDesign;
use App\Models\Contact;
use App\Models\EventConfiguration;
use App\Models\Setting;
use App\Notifications\GotaCertificateMail;
use App\Support\SectionGeography;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as RenderedPdf;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

/**
 * Builds GOTA operator certificates: one per person who made contacts at
 * the GOTA station, with their contact count, first contact and farthest
 * contact.
 *
 * GOTA is a Field Day class only, so other events have no certificates.
 */
class GotaCertificateService
{
    /** The logo's box on the certificate, in CSS px. */
    private const LOGO_MAX_WIDTH = 140;

    private const LOGO_MAX_HEIGHT = 115;

    /**
     * The key that groups an operator's contacts, as used in certificate links.
     *
     * A linked user is keyed by id; a walk-up without an account by their typed name.
     */
    public static function operatorKey(?int $userId, ?string $firstName, ?string $lastName): string
    {
        return $userId
            ? 'user-'.$userId
            : 'name-'.mb_strtolower(trim($firstName.' '.$lastName));
    }

    /**
     * GOTA operators for the event, for picking whose certificate to print.
     *
     * @return list<array{key: string, name: string, first_name: string, callsign: ?string, contact_count: int}>
     */
    public function operators(EventConfiguration $config): array
    {
        return $this->groupedContacts($config)
            ->map(fn (Collection $contacts, string $key): array => [
                'key' => $key,
                'name' => $this->operatorName($contacts->first()),
                'first_name' => $this->operatorFirstName($contacts->first()),
                'callsign' => $this->operatorCallsign($contacts->first()),
                'contact_count' => $contacts->count(),
            ])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    /**
     * Certificate data for every GOTA operator, or only the one with $operatorKey.
     *
     * @return list<array{name: string, callsign: ?string, contact_count: int, first_contact: array{callsign: string, location: ?string, section: ?string, state: ?string, time: CarbonInterface}, farthest: ?array{callsign: string, location: string, section: string, state: ?string, miles: int}}>
     */
    public function certificates(EventConfiguration $config, ?string $operatorKey = null): array
    {
        $origin = $this->origin($config);

        return $this->groupedContacts($config)
            ->when($operatorKey !== null, fn (Collection $groups) => $groups->only([$operatorKey]))
            ->map(fn (Collection $contacts): array => $this->certificate($contacts, $origin))
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    /**
     * Shared details printed on every certificate.
     *
     * @return array{station_callsign: string, gota_callsign: ?string, club_name: ?string, event_name: string, event_date: string, event_year: string, location: ?string, logo: ?array{src: string, width: int, height: int}, design: string, background: string}
     */
    public function eventDetails(EventConfiguration $config, ?GotaCertificateDesign $design = null): array
    {
        $design ??= GotaCertificateDesign::current();
        $event = $config->event;
        $start = $event->start_time;
        $end = $event->end_time;

        $date = match (true) {
            $start->isSameDay($end) => $start->format('F j, Y'),
            $start->isSameMonth($end) => $start->format('F j').'–'.$end->format('j, Y'),
            default => $start->format('F j').' – '.$end->format('F j, Y'),
        };

        $place = collect([$config->city, $config->state])->filter()->implode(', ');

        return [
            'station_callsign' => $config->callsign,
            'gota_callsign' => $config->gota_callsign,
            'club_name' => $config->club_name,
            'event_name' => $event->name,
            'event_date' => $date,
            'event_year' => (string) $start->year,
            'location' => $place !== '' ? $place : null,
            'logo' => $this->logo($config),
            'design' => $design->value,
            'background' => $design->backgroundPath(),
        ];
    }

    /**
     * How many non-duplicate GOTA contacts an operator has in the event.
     */
    public function contactCount(EventConfiguration $config, ?int $userId, ?string $firstName, ?string $lastName): int
    {
        if (! $this->offersCertificates($config)) {
            return 0;
        }

        $query = Contact::where('event_configuration_id', $config->id)
            ->where('is_gota_contact', true)
            ->notDuplicate();

        if ($userId) {
            return $query->where('gota_operator_user_id', $userId)->count();
        }

        $firstName = mb_strtolower(trim((string) $firstName));
        $lastName = mb_strtolower(trim((string) $lastName));

        if ($firstName === '' && $lastName === '') {
            return 0;
        }

        return $query->whereNull('gota_operator_user_id')
            ->whereRaw("LOWER(TRIM(COALESCE(gota_operator_first_name, ''))) = ?", [$firstName])
            ->whereRaw("LOWER(TRIM(COALESCE(gota_operator_last_name, ''))) = ?", [$lastName])
            ->count();
    }

    /**
     * Subject and message for sharing or emailing a certificate.
     *
     * @return array{subject: string, body: string}
     */
    public function shareMessage(EventConfiguration $config, string $firstName, int $contactCount): array
    {
        $message = $this->message($config, $firstName, $contactCount);

        return [
            'subject' => $message['subject'],
            'body' => implode("\n\n", [
                $message['greeting'],
                ...$message['lines'],
                $message['sign_off']."\n".$message['club'],
            ]),
        ];
    }

    /**
     * The certificate message in parts, for the share text and the email.
     *
     * @return array{subject: string, greeting: string, lines: list<string>, sign_off: string, club: string}
     */
    public function message(EventConfiguration $config, string $firstName, int $contactCount): array
    {
        $club = $config->club_name ?: $config->callsign;
        $station = $config->gota_callsign ?: $config->callsign;
        $contacts = trans_choice(':count radio contact|:count radio contacts', $contactCount);

        return [
            'subject' => "Your radio certificate from {$club}",
            'greeting' => trim($firstName) !== '' ? 'Hi '.trim($firstName).',' : 'Hi,',
            'lines' => [
                "Thanks for joining us at {$config->event->name}. You made {$contacts} from {$station}. Your certificate is attached.",
                'Want to try more? Ask us about getting your amateur radio license. We\'d love to help.',
            ],
            'sign_off' => 'Best wishes,',
            'club' => $club,
        ];
    }

    /**
     * What the share dialog needs for one operator's certificate.
     *
     * @param  string  $url  where the dialog opens and downloads the PDF
     * @return array{url: string, filename: string, name: string, subject: string, body: string, can_email: bool}
     */
    public function share(EventConfiguration $config, string $url, string $name, string $firstName, int $contactCount): array
    {
        return [
            'url' => $url,
            'filename' => $this->filename($config, $name !== '' ? $name : null),
            'name' => $name,
            ...$this->shareMessage($config, $firstName, $contactCount),
            'can_email' => $this->canEmail(),
        ];
    }

    /**
     * Emails one operator's certificate, PDF attached, from the app's mail
     * server. Each signed-in user can send ten every ten minutes, so a shared
     * screen can't become a way to send bulk mail.
     *
     * @return array{ok: bool, message: string}
     */
    public function email(EventConfiguration $config, string $operatorKey, string $firstName, string $email): array
    {
        $email = trim($email);

        if (! $this->canEmail()) {
            return ['ok' => false, 'message' => 'This server can’t send email. Use Write an email instead.'];
        }

        if (Validator::make(['email' => $email], ['email' => ['required', 'email:rfc', 'max:255']])->fails()) {
            return ['ok' => false, 'message' => 'Enter a valid email address.'];
        }

        if (! RateLimiter::attempt('gota-certificate-mail:'.auth()->id(), 10, fn () => true, 600)) {
            return ['ok' => false, 'message' => 'Too many emails sent. Wait a few minutes, then try again.'];
        }

        $rendered = $this->pdf($config, $operatorKey);

        if ($rendered === null) {
            return ['ok' => false, 'message' => 'This operator doesn’t have any contacts on a certificate yet.'];
        }

        try {
            Notification::route('mail', $email)->notifyNow(new GotaCertificateMail(
                $this->message($config, $firstName, $rendered['contact_count']),
                $rendered['pdf']->output(),
                $rendered['filename'],
                Setting::get('contact_email') ?: null,
            ));
        } catch (Throwable $exception) {
            report($exception);

            return ['ok' => false, 'message' => 'Couldn’t send the email. Check the mail settings, or use Write an email instead.'];
        }

        return ['ok' => true, 'message' => "Certificate sent to {$email}."];
    }

    /**
     * Whether the app can send email itself. With the log or array mailer
     * nothing leaves the server, so only the mail app draft is offered.
     */
    public function canEmail(): bool
    {
        return ! in_array(config('mail.default'), ['log', 'array'], true);
    }

    /**
     * The certificates PDF, one page per operator, or null when there's
     * nobody to print.
     *
     * @return array{pdf: RenderedPdf, filename: string, name: string, contact_count: int}|null
     */
    public function pdf(EventConfiguration $config, ?string $operatorKey = null, ?GotaCertificateDesign $design = null): ?array
    {
        $certificates = $this->certificates($config, $operatorKey);

        if ($certificates === []) {
            return null;
        }

        $pdf = Pdf::loadView('reports.gota-certificate-pdf', [
            'certificates' => $certificates,
            ...$this->eventDetails($config, $design),
        ])
            ->setPaper('letter', 'landscape')
            // Shared from phones: embedding only the glyphs used keeps the
            // fonts to a few dozen KB.
            ->setOption('isFontSubsettingEnabled', true);

        return [
            'pdf' => $pdf,
            'filename' => $this->filename($config, $operatorKey !== null ? $certificates[0]['name'] : null),
            'name' => $certificates[0]['name'],
            'contact_count' => $certificates[0]['contact_count'],
        ];
    }

    /**
     * File name for a certificate PDF: every operator, or one by name.
     */
    public function filename(EventConfiguration $config, ?string $operatorName = null): string
    {
        $callsign = strtolower(str_replace('/', '_', $config->callsign));
        $year = $config->event->start_time->year;

        if ($operatorName === null) {
            return "{$callsign}-{$year}-gota-certificates.pdf";
        }

        $slug = Str::slug($operatorName) ?: 'operator';

        return "{$callsign}-{$year}-gota-certificate-{$slug}.pdf";
    }

    /**
     * GOTA only exists at Field Day.
     */
    private function offersCertificates(EventConfiguration $config): bool
    {
        return $config->event?->loadMissing('eventType')->eventType?->code === 'FD';
    }

    /**
     * Non-duplicate GOTA contacts grouped by operator, earliest contact first.
     *
     * @return Collection<string, Collection<int, Contact>>
     */
    private function groupedContacts(EventConfiguration $config): Collection
    {
        if (! $this->offersCertificates($config)) {
            return collect();
        }

        return Contact::where('event_configuration_id', $config->id)
            ->where('is_gota_contact', true)
            ->notDuplicate()
            ->with(['section', 'gotaOperator'])
            ->orderBy('qso_time')
            ->orderBy('id')
            ->get()
            ->toBase()
            ->groupBy(fn (Contact $c): string => self::operatorKey(
                $c->gota_operator_user_id,
                $c->gota_operator_first_name,
                $c->gota_operator_last_name,
            ));
    }

    /**
     * @param  Collection<int, Contact>  $contacts
     * @param  array{0: float, 1: float}|null  $origin
     * @return array{name: string, callsign: ?string, contact_count: int, first_contact: array{callsign: string, location: ?string, section: ?string, state: ?string, time: CarbonInterface}, farthest: ?array{callsign: string, location: string, section: string, state: ?string, miles: int}}
     */
    private function certificate(Collection $contacts, ?array $origin): array
    {
        $first = $contacts->first();

        return [
            'name' => $this->operatorName($first),
            'callsign' => $this->operatorCallsign($first),
            'contact_count' => $contacts->count(),
            'first_contact' => [
                'callsign' => $first->callsign,
                'location' => SectionGeography::placeName($first->section?->code, $first->section?->name),
                'section' => $first->section?->name,
                'state' => SectionGeography::state($first->section?->code, $first->section?->name),
                'time' => $first->qso_time,
            ],
            'farthest' => $origin !== null ? $this->farthest($contacts, $origin) : null,
        ];
    }

    /**
     * The contact farthest from the station, using the contact's grid square
     * when logged and its section's approximate centre otherwise.
     *
     * @param  Collection<int, Contact>  $contacts
     * @param  array{0: float, 1: float}  $origin
     * @return array{callsign: string, location: string, section: string, state: ?string, miles: int}|null
     */
    private function farthest(Collection $contacts, array $origin): ?array
    {
        $best = null;
        $bestMiles = -1.0;

        foreach ($contacts as $contact) {
            $point = SectionGeography::gridPoint($contact->grid_square)
                ?? SectionGeography::point($contact->section?->code);

            if ($point === null) {
                continue;
            }

            $miles = SectionGeography::miles($origin, $point);

            if ($miles > $bestMiles) {
                $best = $contact;
                $bestMiles = $miles;
            }
        }

        if ($best === null) {
            return null;
        }

        return [
            'callsign' => $best->callsign,
            'location' => SectionGeography::placeName($best->section?->code, $best->section?->name)
                ?? strtoupper((string) $best->grid_square),
            'section' => $best->section?->name ?? strtoupper((string) $best->grid_square),
            'state' => SectionGeography::state($best->section?->code, $best->section?->name),
            'miles' => (int) round($bestMiles),
        ];
    }

    /**
     * The station's position: its saved coordinates, or its grid square.
     *
     * @return array{0: float, 1: float}|null
     */
    private function origin(EventConfiguration $config): ?array
    {
        if ($config->has_location) {
            return [(float) $config->latitude, (float) $config->longitude];
        }

        return SectionGeography::gridPoint($config->grid_square);
    }

    /**
     * The logo for the certificate's logo box, inlined and fitted to it: the
     * club logo from Site Branding, else the event's own logo, else the Field
     * Day Commander logo, so the box is never empty. Same order as the public
     * page.
     *
     * dompdf can't read the storage disk (its chroot is the public folder),
     * so the image goes in as a data URI with explicit dimensions.
     *
     * @return array{src: string, width: int, height: int}|null
     */
    private function logo(EventConfiguration $config): ?array
    {
        foreach ($this->logoCandidates($config) as ['file' => $file]) {
            $logo = $this->fittedLogo($file);

            if ($logo !== null) {
                return $logo;
            }
        }

        return null;
    }

    /**
     * Public URL of the logo certificates use, for the Site Branding preview.
     */
    public function logoUrl(?EventConfiguration $config): ?string
    {
        foreach ($this->logoCandidates($config) as ['file' => $file, 'url' => $url]) {
            if ($this->logoSize($file) !== null) {
                return $url;
            }
        }

        return null;
    }

    /**
     * Logo files to try in order, with their public URLs.
     *
     * @return list<array{file: string, url: string}>
     */
    private function logoCandidates(?EventConfiguration $config): array
    {
        $sitePath = Setting::get('site_logo_path');
        $disk = Storage::disk('public');
        $defaultLogo = '/'.ltrim((string) config('branding.default_logo', '/images/logo.png'), '/');

        $candidates = [
            $sitePath && $disk->exists($sitePath) ? ['file' => $disk->path($sitePath), 'url' => $disk->url($sitePath)] : null,
            $config?->logo_path ? ['file' => public_path(ltrim($config->logo_path, '/')), 'url' => asset(ltrim($config->logo_path, '/'))] : null,
            ['file' => public_path(ltrim($defaultLogo, '/')), 'url' => asset(ltrim($defaultLogo, '/'))],
            ['file' => public_path('images/logo.png'), 'url' => asset('images/logo.png')],
        ];

        return array_values(array_filter($candidates));
    }

    /**
     * A PNG or JPEG file as a data URI scaled to fit the logo box, or null
     * when the file is missing or isn't one of those.
     *
     * @return array{src: string, width: int, height: int}|null
     */
    private function fittedLogo(string $file): ?array
    {
        $size = $this->logoSize($file);

        if ($size === null) {
            return null;
        }

        [$width, $height] = $size;
        $scale = min(self::LOGO_MAX_WIDTH / $width, self::LOGO_MAX_HEIGHT / $height, 1);

        return [
            'src' => 'data:'.$size['mime'].';base64,'.base64_encode((string) file_get_contents($file)),
            'width' => max(1, (int) round($width * $scale)),
            'height' => max(1, (int) round($height * $scale)),
        ];
    }

    /**
     * A PNG or JPEG's getimagesize() result, or null for anything else.
     *
     * @return array{0: int, 1: int, mime: string}|null
     */
    private function logoSize(string $file): ?array
    {
        $size = is_file($file) ? @getimagesize($file) : false;

        if ($size === false || ! in_array($size['mime'], ['image/png', 'image/jpeg'], true)) {
            return null;
        }

        return $size;
    }

    private function operatorName(Contact $contact): string
    {
        if ($contact->gota_operator_user_id && $contact->gotaOperator) {
            $name = trim($contact->gotaOperator->first_name.' '.$contact->gotaOperator->last_name);

            return $name !== '' ? $name : (string) $contact->gotaOperator->call_sign;
        }

        return trim($contact->gota_operator_first_name.' '.$contact->gota_operator_last_name);
    }

    private function operatorFirstName(Contact $contact): string
    {
        if ($contact->gota_operator_user_id && $contact->gotaOperator) {
            return trim((string) $contact->gotaOperator->first_name);
        }

        return trim((string) $contact->gota_operator_first_name);
    }

    private function operatorCallsign(Contact $contact): ?string
    {
        if ($contact->gota_operator_user_id && $contact->gotaOperator) {
            return $contact->gotaOperator->call_sign;
        }

        return $contact->gota_operator_callsign ?: null;
    }
}
