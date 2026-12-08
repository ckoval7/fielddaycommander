<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Browser\Support;

use App\Enums\ClubMemberStatus;
use App\Enums\InterestAvailability;
use App\Enums\PowerSource;
use App\Enums\VisitorCategory;
use App\Models\Band;
use App\Models\Contact;
use App\Models\Equipment;
use App\Models\EquipmentEvent;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\EventInterest;
use App\Models\EventType;
use App\Models\GuestbookEntry;
use App\Models\Message;
use App\Models\Mode;
use App\Models\OperatingClass;
use App\Models\OperatingSession;
use App\Models\Organization;
use App\Models\Section;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\ShiftRole;
use App\Models\Station;
use App\Models\User;
use App\Services\AggregateEntryService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * An event in progress with enough data that every screen renders its full
 * layout: stations, an open operating session, contacts across bands and
 * modes, operators, shifts (including ended shifts nobody resolved), guestbook
 * entries, personal and club equipment, and message traffic.
 *
 * Faker is seeded, so names, callsigns and other generated text are the same
 * on every run and failures point at the same elements.
 */
final class FieldDayScene
{
    public function __construct(
        public readonly User $admin,
        public readonly Event $event,
        public readonly EventConfiguration $config,
        public readonly Station $station,
        public readonly OperatingSession $session,
    ) {}

    /**
     * @param  string  $eventType  FD for Field Day or WFD for Winter Field Day.
     */
    public static function create(string $eventType = 'FD'): self
    {
        $admin = self::seedAdmin();
        $operators = User::factory()->count(5)->create(['password_changed_at' => now()]);
        $operators->each(fn (User $user) => $user->syncRoles(['Operator']));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $type = EventType::where('code', $eventType)->firstOrFail();
        $isWinter = $eventType === 'WFD';
        $event = Event::factory()->create([
            'name' => ($isWinter ? 'Winter Field Day' : 'Field Day').' 2026 Browser Test',
            'event_type_id' => $type->id,
            'year' => 2026,
            'start_time' => now()->subHours(6),
            'end_time' => now()->addHours(18),
            'setup_allowed_from' => now()->subHours(30),
        ]);
        $config = EventConfiguration::factory()->create([
            'event_id' => $event->id,
            'created_by_user_id' => $admin->id,
            'callsign' => 'W1AW',
            'section_id' => Section::where('code', 'CT')->value('id'),
            'operating_class_id' => OperatingClass::where('event_type_id', $type->id)->where('code', $isWinter ? 'O' : 'A')->value('id'),
            'transmitter_count' => 3,
            'is_active' => true,
            'guestbook_enabled' => true,
            'interest_form_enabled' => true,
        ]);

        $stations = collect(['Phone 1', 'CW 1', 'Digital 1'])->map(fn (string $name) => Station::factory()->create([
            'event_configuration_id' => $config->id,
            'name' => $name,
        ]));
        $station = $stations->first();
        $session = OperatingSession::factory()->active()->create([
            'station_id' => $station->id,
            'operator_user_id' => $admin->id,
            'band_id' => Band::where('name', '20m')->value('id'),
            'mode_id' => Mode::where('name', 'Phone')->value('id'),
            'power_watts' => 100,
            'qso_count' => 0,
        ]);

        self::contacts($config, $session, $admin);
        self::shifts($config, $admin, $operators->all());
        self::guestbook($config, $admin);
        self::equipment($event, $stations->all(), $admin);
        self::interests($config);
        Message::factory()->count(3)->create(['event_configuration_id' => $config->id, 'user_id' => $admin->id]);

        return new self($admin, $event, $config, $station, $session);
    }

    /**
     * A Field Day that starts in three days with nothing prepared yet: no
     * interest form, shifts, equipment, bulletin schedule or guestbook
     * entries, and the interest form closed. The dashboard shows its
     * get-ready checklist rather than the widgets.
     */
    public static function upcoming(): self
    {
        $admin = self::seedAdmin();

        $type = EventType::where('code', 'FD')->firstOrFail();
        $event = Event::factory()->create([
            'name' => 'Field Day 2026 Browser Test',
            'event_type_id' => $type->id,
            'year' => 2026,
            'start_time' => now()->addDays(3),
            'end_time' => now()->addDays(4),
            'setup_allowed_from' => now()->addDays(2),
        ]);
        $config = EventConfiguration::factory()->create([
            'event_id' => $event->id,
            'created_by_user_id' => $admin->id,
            'callsign' => 'W1AW',
            'section_id' => Section::where('code', 'CT')->value('id'),
            'operating_class_id' => OperatingClass::where('event_type_id', $type->id)->where('code', 'A')->value('id'),
            'transmitter_count' => 3,
            'is_active' => true,
            'guestbook_enabled' => true,
            'interest_form_enabled' => false,
        ]);
        $station = Station::factory()->create(['event_configuration_id' => $config->id, 'name' => 'Phone 1']);
        $session = OperatingSession::factory()->create([
            'station_id' => $station->id,
            'operator_user_id' => $admin->id,
            'start_time' => now()->subHour(),
            'end_time' => now()->subMinutes(30),
        ]);

        return new self($admin, $event, $config, $station, $session);
    }

    /**
     * Seeds the reference data and the W1AW System Administrator every scene
     * signs in as. Faker is seeded first so generated data never changes.
     */
    private static function seedAdmin(): User
    {
        fake()->seed(20260627);
        mt_srand(20260627);

        test()->seed(DatabaseSeeder::class);

        DB::table('system_config')->updateOrInsert(['key' => 'setup_completed'], ['value' => 'true']);

        $admin = User::factory()->create([
            'call_sign' => 'W1AW',
            'first_name' => 'Hiram',
            'last_name' => 'Maxim',
            'email' => 'w1aw@example.com',
            'password_changed_at' => now(),
        ]);
        $admin->syncRoles(['System Administrator']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $admin;
    }

    /**
     * Links a second callsign's event to this one, as a club running two
     * entries from one site would, with its own stations, session and
     * contacts. Returns the second event's scene.
     */
    public function linkSecondCallsign(): self
    {
        $event = Event::factory()->create([
            'name' => 'Field Day 2026 Second Call',
            'event_type_id' => $this->event->event_type_id,
            'year' => 2026,
            'start_time' => $this->event->start_time,
            'end_time' => $this->event->end_time,
            'setup_allowed_from' => $this->event->setup_allowed_from,
            'linked_event_id' => $this->event->id,
        ]);
        $config = EventConfiguration::factory()->create([
            'event_id' => $event->id,
            'created_by_user_id' => $this->admin->id,
            'callsign' => 'K1ABC',
            'section_id' => $this->config->section_id,
            'operating_class_id' => $this->config->operating_class_id,
            'transmitter_count' => 2,
            'is_active' => true,
        ]);
        $station = Station::factory()->create(['event_configuration_id' => $config->id, 'name' => 'Phone 2']);
        Station::factory()->create(['event_configuration_id' => $config->id, 'name' => 'CW 2']);
        $session = OperatingSession::factory()->active()->create([
            'station_id' => $station->id,
            'operator_user_id' => $this->admin->id,
            'band_id' => Band::where('name', '40m')->value('id'),
            'mode_id' => Mode::where('name', 'CW')->value('id'),
            'power_watts' => 100,
            'qso_count' => 0,
        ]);
        self::contacts($config, $session, $this->admin);

        return new self($this->admin, $event, $config, $station, $session);
    }

    /**
     * Turns on home entries for this event and adds three members operating
     * from home: one approved with a log, one waiting for approval, and the
     * returned member, approved with a log of their own.
     */
    public function addHomeMembers(): User
    {
        $this->config->update(['club_name' => 'Podunk Hollow Amateur Radio Club']);
        $service = app(AggregateEntryService::class);
        $service->configure($this->event, true, true);
        $club = $this->event->fresh(['eventConfiguration', 'eventType']);

        $type = $this->event->event_type_id;
        $classId = fn (string $code): int => OperatingClass::where('event_type_id', $type)->where('code', $code)->value('id');

        $members = collect(['K1HOM' => 'D', 'N1PND' => 'E', 'KC1MOB' => 'C'])->map(function (string $class, string $call) use ($service, $club, $classId): Event {
            $owner = User::factory()->create(['call_sign' => $call, 'password_changed_at' => now()]);
            $owner->syncRoles(['Operator']);

            return $service->createEntry($club, $owner, [
                'callsign' => $call,
                'operating_class_id' => $classId($class),
                'transmitter_count' => 1,
                'section_id' => $this->config->section_id,
                'max_power_watts' => 100,
                'power_source' => $class === 'D' ? PowerSource::CommercialMains->value : PowerSource::Battery->value,
            ]);
        });

        foreach (['K1HOM', 'KC1MOB'] as $call) {
            $entry = $members[$call];
            $service->setStatus($entry, ClubMemberStatus::Approved);
            $config = $entry->eventConfiguration;
            $session = OperatingSession::factory()->active()->create([
                'station_id' => $config->stations()->first()->id,
                'operator_user_id' => $config->owner_user_id,
                'band_id' => Band::where('name', '20m')->value('id'),
                'mode_id' => Mode::where('name', 'Phone')->value('id'),
                'power_watts' => 100,
                'qso_count' => 0,
            ]);
            self::contacts($config, $session, $config->owner);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $members['K1HOM']->eventConfiguration->owner;
    }

    /**
     * Fills {event}, {config}, {station} and {session} in a path.
     */
    public function path(string $template): string
    {
        return strtr($template, [
            '{event}' => (string) $this->event->id,
            '{config}' => (string) $this->config->id,
            '{station}' => (string) $this->station->id,
            '{session}' => (string) $this->session->id,
        ]);
    }

    private static function contacts(EventConfiguration $config, OperatingSession $session, User $logger): void
    {
        $bands = Band::whereIn('name', ['80m', '40m', '20m', '15m', '10m', '2m'])->pluck('id')->all();
        $modes = Mode::pluck('id')->all();
        $sections = Section::pluck('id')->all();
        $callsigns = ['K1ABC', 'N2XYZ', 'W3LONGCALL/QRP', 'VE3AAA', 'KD9QRS', 'VA7/DL1ABC/P'];

        for ($i = 0; $i < 40; $i++) {
            Contact::factory()->create([
                'event_configuration_id' => $config->id,
                'operating_session_id' => $session->id,
                'logger_user_id' => $logger->id,
                'callsign' => $callsigns[$i] ?? strtoupper(fake()->bothify('?#???')),
                'band_id' => $bands[$i % count($bands)],
                'mode_id' => $modes[$i % count($modes)],
                'section_id' => $sections[$i % count($sections)],
                'qso_time' => now()->subMinutes(5 + $i * 7),
            ]);
        }
    }

    /**
     * @param  list<User>  $operators
     */
    private static function shifts(EventConfiguration $config, User $admin, array $operators): void
    {
        $roles = collect(['Station Operator', 'Safety Officer', 'Public Information Table'])
            ->map(fn (string $name, int $i) => ShiftRole::factory()->create([
                'event_configuration_id' => $config->id,
                'name' => $name,
                'sort_order' => $i,
            ]));

        // Ended shifts whose assignments were never marked worked or no-show.
        foreach ([-8, -5] as $hoursAgo) {
            $shift = Shift::factory()->create([
                'event_configuration_id' => $config->id,
                'shift_role_id' => $roles[0]->id,
                'start_time' => now()->addHours($hoursAgo),
                'end_time' => now()->addHours($hoursAgo + 2),
                'capacity' => 2,
            ]);
            ShiftAssignment::factory()->create(['shift_id' => $shift->id, 'user_id' => $operators[0]->id]);
            ShiftAssignment::factory()->create(['shift_id' => $shift->id, 'user_id' => $operators[1]->id]);
        }

        $current = Shift::factory()->create([
            'event_configuration_id' => $config->id,
            'shift_role_id' => $roles[1]->id,
            'start_time' => now()->subHour(),
            'end_time' => now()->addHours(2),
        ]);
        ShiftAssignment::factory()->checkedIn()->create(['shift_id' => $current->id, 'user_id' => $admin->id]);

        foreach ($roles as $i => $role) {
            Shift::factory()->open()->create([
                'event_configuration_id' => $config->id,
                'shift_role_id' => $role->id,
                'start_time' => now()->addHours(3 + $i * 2),
                'end_time' => now()->addHours(5 + $i * 2),
                'capacity' => 3,
            ]);
        }
    }

    private static function guestbook(EventConfiguration $config, User $admin): void
    {
        foreach (VisitorCategory::cases() as $i => $category) {
            GuestbookEntry::factory()->create([
                'event_configuration_id' => $config->id,
                'visitor_category' => $category,
                'comments' => $i === 0 ? 'Stopped by with the scout troop and stayed for the whole 20 meter pileup; thank you all!' : null,
                'is_verified' => $i % 2 === 0,
                'verified_by' => $i % 2 === 0 ? $admin->id : null,
                'verified_at' => $i % 2 === 0 ? now() : null,
            ]);
        }
    }

    /**
     * Interest-form responses, one with a long note and an address that has to wrap.
     */
    private static function interests(EventConfiguration $config): void
    {
        EventInterest::factory()->create([
            'event_configuration_id' => $config->id,
            'email' => 'a-very-long-address-for-wrapping@radio-club-example.org',
            'availability' => InterestAvailability::cases(),
            'notes' => 'I can bring a 2 kW generator and a 40 foot push-up mast, but I have to leave by 6 PM on Saturday.',
        ]);
        EventInterest::factory()->count(2)->create(['event_configuration_id' => $config->id]);
    }

    /**
     * @param  list<Station>  $stations
     */
    private static function equipment(Event $event, array $stations, User $admin): void
    {
        $club = Organization::factory()->create(['name' => 'Test Radio Club']);
        $items = collect([
            Equipment::factory()->create(['owner_user_id' => $admin->id, 'make' => 'Yaesu', 'model' => 'FT-991A']),
            Equipment::factory()->create(['owner_user_id' => $admin->id, 'make' => 'Bioenno', 'model' => 'BLF-1220A']),
        ])->merge(Equipment::factory()->count(4)->create(['owner_user_id' => null, 'owner_organization_id' => $club->id]));

        foreach ($items as $i => $item) {
            EquipmentEvent::factory()->create([
                'equipment_id' => $item->id,
                'event_id' => $event->id,
                'station_id' => $stations[$i % count($stations)]->id,
            ]);
        }
    }
}
