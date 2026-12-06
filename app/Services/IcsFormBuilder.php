<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Services;

use App\Enums\IcsPosition;
use App\Models\EventConfiguration;
use App\Models\Message;
use App\Models\OperationalPeriod;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\ShiftRole;
use App\Models\Station;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Builds the field values for FEMA's fillable ICS PDFs.
 *
 * Each form is returned as a list of pages, and each page as a map of the
 * FEMA PDF's own field names to values. The browser fills one blank copy of
 * the form per page and merges them, so the field mapping lives here where it
 * can be tested.
 *
 * The operational period sets the dates in each form's header. A saved
 * period also limits the people on the ICS-205A and 211 to those whose
 * shifts overlap it; the whole-event period (an unsaved one, used when the
 * event has no periods) limits nothing.
 *
 * A form whose later pages use another page of FEMA's PDF (the ICS-214's
 * continuation page) also gives the template page index for each page in
 * "layout", and where FEMA's instruction pages start in "instructions_from".
 *
 * @phpstan-type IcsForm array{template: string, filename: string, pages: list<array<string, string>>, layout?: list<int>, instructions_from?: int}
 */
class IcsFormBuilder
{
    /**
     * Table rows on one page of the ICS-205 and ICS-211.
     */
    public const ROWS_PER_PAGE = 8;

    /**
     * Table rows on one page of the ICS-205A.
     */
    public const COMMS_LIST_ROWS_PER_PAGE = 34;

    /**
     * Activity rows on the ICS-214's first page and on each continuation
     * page, and the people its "Resources Assigned" table holds.
     */
    public const ACTIVITY_FIRST_PAGE_ROWS = 24;

    public const ACTIVITY_CONTINUATION_ROWS = 36;

    public const ACTIVITY_RESOURCE_ROWS = 8;

    /**
     * Characters of activity per ICS-214 row before it wraps onto the next,
     * so capitals at the form's 10pt still fit.
     */
    private const ACTIVITY_LINE_LENGTH = 72;

    /**
     * ICS-203 positions with one box: everyone in them shares it.
     *
     * @var array<string, string>
     */
    private const ORG_SINGLE_BOXES = [
        'deputy_incident_commander' => 'Deputy_2',
        'safety_officer' => 'Safety Officer_3',
        'public_information_officer' => 'Public Info Officer',
        'liaison_officer' => 'Liaison Officer_2',
        'planning_chief' => 'Planning Section Chief',
        'planning_deputy' => 'Planning Section Deputy',
        'resources_unit' => 'Planning Section Resources Unit',
        'situation_unit' => 'Planning Section Situation Unit',
        'documentation_unit' => 'Planning Section Documentation Unit',
        'demobilization_unit' => 'Planning Section Demobilization Unit',
        'logistics_chief' => 'Logistics Section Chief',
        'logistics_deputy' => 'Logistics Section Deputy',
        'support_branch_director' => 'Support Branch Director',
        'supply_unit' => 'Support Branch Supply Unit',
        'facilities_unit' => 'Support Branch Facilities Unit',
        'ground_support_unit' => 'Support Branch Ground Support Unit',
        'service_branch_director' => 'Service Branch Director',
        'communications_unit' => 'Service Branch Communications Unit',
        'medical_unit' => 'Service Branch Medical Unit',
        'food_unit' => 'Service Branch Food Unit',
        'air_operations_branch_director' => 'Air Ops Branch Dir',
        'finance_chief' => 'Finance/Adminsitration Section Chief',
        'finance_deputy' => 'Finance/Adminsitration Section Deputy',
        'time_unit' => 'Finance/Adminsitration Section Time Unit',
        'procurement_unit' => 'Finance/Adminsitration Section Procurement Unit',
        'compensation_claims_unit' => 'Finance/Adminsitration Section CompClaims Unit',
        'cost_unit' => 'Finance/Adminsitration Section Cost Unit',
    ];

    /**
     * ICS-203 positions with a box per person, in order. People past the
     * last box share it.
     *
     * @var array<string, list<string>>
     */
    private const ORG_PERSON_BOXES = [
        'incident_commander' => ['ICUCs', '3 Incident Commanders and Command StaffRow2', '3 Incident Commanders and Command StaffRow3'],
        'operations_chief' => ['Operations Section Chief 1', 'Operations Section Chief 2'],
        'operations_deputy' => ['Operations Section Deputy 1', 'Operations Section Deputy 2'],
        'staging_area' => ['Operations Section Staging Area 1', 'Operations Section Staging Area 2'],
        'branch_director' => ['Branch Director 1', 'Branch Director 2', 'Branch Director 3', 'Branch Director 4', 'Branch Director 5', 'Branch Director 6'],
        'branch_deputy' => ['Branch Director Deputy 1', 'Branch Director Deputy 2', 'Branch Director Deputy 3', 'Branch Director Deputy 4', 'Branch Director Deputy 5', 'Branch Director Deputy 6'],
    ];

    private const DATE_FORMAT = 'Y-m-d';

    private const TIME_FORMAT = 'H:i';

    private const DATETIME_FORMAT = 'Y-m-d H:i';

    /**
     * Digital voice and data modes, reported as "D" in the ICS-205 mode column.
     */
    private const DIGITAL_MODES = ['DMR', 'D-STAR', 'DSTAR', 'P25', 'NXDN', 'C4FM', 'FUSION', 'YSF', 'M17', 'PACKET', 'APRS', 'WINLINK', 'VARA', 'DIGITAL'];

    /**
     * ICS-205 Incident Radio Communications Plan: one row per channel.
     *
     * @return IcsForm
     */
    public function ics205(EventConfiguration $config, ?User $preparedBy, ?OperationalPeriod $period = null): array
    {
        $event = $config->event;
        $period ??= $this->wholeEvent($config);

        $header = [
            '1 Incident Name_8' => (string) $event->name,
            '2 Date/Time Prepared' => $this->now()->format(self::DATETIME_FORMAT),
            ...$this->periodFields($period),
            '5 Special Instructions' => "Club callsign: {$config->callsign}",
            '6 Prepared by Communications Unit Leader Name' => $this->personName($preparedBy),
            'DateTime_8' => $this->now()->format(self::DATETIME_FORMAT),
        ];

        $channels = $this->channels($config);

        return [
            'template' => asset('forms/ics/ics-205.pdf'),
            'filename' => $this->filename('ics-205', $event->name),
            'pages' => $this->paginate($header, $channels, function (array $channel, int $row, int $number): array {
                return [
                    "Ch Row{$row}" => (string) $number,
                    "FunctionRow{$row}" => $channel['function'],
                    "Channel NameTrunked Radio System TalkgroupRow{$row}" => $channel['name'],
                    "AssignmentRow{$row}" => $channel['assignment'],
                    "RX Freq N or WRow{$row}" => $channel['rx'],
                    "RX ToneNACRow{$row}" => $channel['tone'],
                    "TX Freq N or WRow{$row}" => $channel['tx'],
                    "TX ToneNACRow{$row}" => $channel['tone'],
                    "Mode A D or MRow{$row}" => $channel['mode_letter'],
                    "RemarksRow{$row}" => $channel['remarks'],
                ];
            }),
        ];
    }

    /**
     * ICS-211 Incident Check-In List: one row per shift check-in, with each
     * person's phone and unexpired credentials.
     *
     * @return IcsForm
     */
    public function ics211(EventConfiguration $config, ?User $preparedBy, ?OperationalPeriod $period = null): array
    {
        $event = $config->event;
        $period ??= $this->wholeEvent($config);

        $header = [
            '1 Incident Name' => (string) $event->name,
            'Start Date' => $this->formatLocal($period->start_time, self::DATE_FORMAT),
            'Start Time' => $this->formatLocal($period->start_time, self::TIME_FORMAT),
            'Name' => $this->personName($preparedBy),
            'PositionTitle_12' => 'Communications',
            'Date/Time' => $this->now()->format(self::DATETIME_FORMAT),
        ];

        $scheduleConfig = $config->scheduleConfiguration();

        $checkIns = ShiftAssignment::query()
            ->whereNotNull('checked_in_at')
            ->whereHas('shift', fn ($query) => $this->shiftsInPeriod($query->forEvent($scheduleConfig->id), $period))
            ->with(['user.credentials', 'shift.shiftRole'])
            ->orderBy('checked_in_at')
            ->get();

        return [
            'template' => asset('forms/ics/ics-211.pdf'),
            'filename' => $this->filename('ics-211', $event->name),
            'pages' => $this->paginate($header, $checkIns, function (ShiftAssignment $assignment, int $row) use ($config): array {
                $role = $assignment->shift?->shiftRole;

                return [
                    "R{$row} Resource Name or ID {$row}" => (string) $assignment->user?->call_sign,
                    "R{$row} Leader's Name {$row}" => $this->personName($assignment->user, withCallsign: false),
                    "R{$row} Total Personnel {$row}" => '1',
                    "R{$row} Agency {$row}" => (string) $config->club_name,
                    "R{$row} Incident Assignment {$row}" => (string) ($role?->tactical_callsign ?: $role?->name),
                    "R{$row} Other Qualifications {$row}" => (string) $assignment->user?->credentialSummary(),
                    "R{$row} Incident Contact {$row}" => (string) $assignment->user?->phone,
                    "R{$row} Date/Time Check In {$row}" => $this->formatLocal($assignment->checked_in_at, self::DATETIME_FORMAT),
                ];
            }),
        ];
    }

    /**
     * ICS-205A Communications List: everyone with a shift at the event, once
     * per role, sorted by last name as the form asks. Contact is their phone
     * and email, followed by any unexpired credentials.
     *
     * @return IcsForm
     */
    public function ics205a(EventConfiguration $config, ?User $preparedBy, ?OperationalPeriod $period = null): array
    {
        $event = $config->event;
        $period ??= $this->wholeEvent($config);

        $header = [
            '1 Incident Name_9' => (string) $event->name,
            ...$this->periodFields($period),
            '4 Prepared by Name' => $this->personName($preparedBy),
            'PositionTitle_8' => 'Communications',
            'DateTime_9' => $this->now()->format(self::DATETIME_FORMAT),
        ];

        $scheduleConfig = $config->scheduleConfiguration();

        $entries = ShiftAssignment::query()
            ->where('status', '!=', ShiftAssignment::STATUS_NO_SHOW)
            ->whereHas('shift', fn ($query) => $this->shiftsInPeriod($query->forEvent($scheduleConfig->id), $period))
            ->whereHas('user')
            ->with(['user.credentials', 'shift.shiftRole'])
            ->get()
            ->unique(fn (ShiftAssignment $assignment) => $assignment->user_id.'-'.$assignment->shift?->shift_role_id)
            ->map(function (ShiftAssignment $assignment): array {
                $user = $assignment->user;
                $role = $assignment->shift?->shiftRole;

                return [
                    'sort' => mb_strtolower("{$user->last_name} {$user->first_name} {$user->call_sign}"),
                    'position' => collect([$role?->name, $role?->tactical_callsign])
                        ->filter()
                        ->unique(fn (string $part) => mb_strtolower($part))
                        ->implode(' / '),
                    'name' => collect([trim("{$user->last_name}, {$user->first_name}", ', '), $user->call_sign])->filter()->implode(', '),
                    'contact' => collect([
                        collect([$user->phone, $user->email])->filter()->implode(', '),
                        $user->credentialSummary(),
                    ])->filter()->implode('; '),
                ];
            })
            ->sortBy('sort')
            ->values();

        return [
            'template' => asset('forms/ics/ics-205a.pdf'),
            'filename' => $this->filename('ics-205a', $event->name),
            'pages' => $this->paginate($header, $entries, fn (array $entry, int $row): array => [
                "Incident Assigned PositionRow{$row}" => $entry['position'],
                "Name AlphabetizedRow{$row}" => $entry['name'],
                "Methods of Contact phone pager cell etcRow{$row}" => $entry['contact'],
            ], self::COMMS_LIST_ROWS_PER_PAGE),
        ];
    }

    /**
     * ICS-203 Organization Assignment List: the people on shifts during the
     * period, in the box their role's ICS position names. Roles without a
     * position are listed as agency or organization representatives.
     *
     * The representative, technical specialist and division/group tables
     * continue on more copies of the form when they run out of rows.
     *
     * @return IcsForm
     */
    public function ics203(EventConfiguration $config, ?User $preparedBy, ?OperationalPeriod $period = null): array
    {
        $event = $config->event;
        $period ??= $this->wholeEvent($config);
        $scheduleConfig = $config->scheduleConfiguration();

        $header = [
            '1 Incident Name' => (string) $event->name,
            ...$this->periodFields($period),
            '9 Prepared by Name' => $this->personName($preparedBy),
            'PositionTitle_6' => 'Communications',
            'DateTime_6' => $this->now()->format(self::DATETIME_FORMAT),
        ];

        $staffing = $this->roleStaffing($scheduleConfig, $period);
        $first = [];

        foreach (self::ORG_SINGLE_BOXES as $position => $field) {
            $first[$field] = $this->peopleIn($staffing, $position)->implode('; ');
        }

        foreach (self::ORG_PERSON_BOXES as $position => $fields) {
            $first = [...$first, ...$this->spreadAcross($this->peopleIn($staffing, $position), $fields)];
        }

        $tables = [
            $this->orgRows($staffing->filter(fn (array $staff): bool => $staff['role']->ics_position === null), $this->numberedRows('AgencyOrganizationRow', 'NameRow', 1, 6)),
            $this->orgRows($staffing->filter(fn (array $staff): bool => $staff['role']->ics_position === IcsPosition::TechnicalSpecialist), [
                [null, 'Planning Section Technical Specialists'],
                ['Technical SpecialistsRow1', '5 Planning SectionRow8'],
                ['Technical SpecialistsRow2', '5 Planning SectionRow9'],
                ['Technical SpecialistsRow3', '5 Planning SectionRow10'],
            ]),
            $this->orgRows($staffing->filter(fn (array $staff): bool => $staff['role']->ics_position === IcsPosition::DivisionGroup), [
                ['Division/Group Identifier 1', 'DivisionGroup Name 1'],
                ['DivisionGroup  Identifier 2', 'DivisionGroup Name 2'],
                ['DivisionGroup  Identifier 3', 'DivisionGroup Name 3'],
                ...$this->numberedRows('DivisionGroup Identifier ', 'DivisionGroup Name ', 4, 15),
            ]),
        ];

        $pageCount = max(1, ...array_map('count', $tables));
        $pages = [];

        for ($page = 0; $page < $pageCount; $page++) {
            $pages[] = array_filter(
                array_merge($header, $page === 0 ? $first : [], ...array_map(fn (array $table): array => $table[$page] ?? [], $tables)),
                fn (string $value): bool => $value !== '',
            );
        }

        return [
            'template' => asset('forms/ics/ics-203.pdf'),
            'filename' => $this->filename('ics-203', $event->name),
            'pages' => $pages,
        ];
    }

    /**
     * Each role with people on its shifts during the period, in role order,
     * with those people in shift order.
     *
     * @return Collection<int, array{role: ShiftRole, people: Collection<int, User>}>
     */
    protected function roleStaffing(EventConfiguration $scheduleConfig, OperationalPeriod $period): Collection
    {
        return ShiftAssignment::query()
            ->where('status', '!=', ShiftAssignment::STATUS_NO_SHOW)
            ->whereHas('shift', fn ($query) => $this->shiftsInPeriod($query->forEvent($scheduleConfig->id), $period))
            ->whereHas('user')
            ->whereHas('shift.shiftRole')
            ->with(['user', 'shift.shiftRole'])
            ->get()
            ->sortBy(fn (ShiftAssignment $assignment): string => $assignment->shift->start_time->format('YmdHis').'-'.mb_strtolower("{$assignment->user->last_name} {$assignment->user->first_name}"))
            ->groupBy(fn (ShiftAssignment $assignment): int => $assignment->shift->shift_role_id)
            ->map(fn (Collection $assignments): array => [
                'role' => $assignments->first()->shift->shiftRole,
                'people' => $assignments->pluck('user')->unique('id')->values(),
            ])
            ->sortBy(fn (array $staff): string => sprintf('%05d-%s', $staff['role']->sort_order, mb_strtolower($staff['role']->name)))
            ->values();
    }

    /**
     * Names of everyone in roles at an ICS position.
     *
     * @param  Collection<int, array{role: ShiftRole, people: Collection<int, User>}>  $staffing
     * @return Collection<int, string>
     */
    protected function peopleIn(Collection $staffing, string $position): Collection
    {
        return $staffing
            ->filter(fn (array $staff): bool => $staff['role']->ics_position?->value === $position)
            ->flatMap(fn (array $staff) => $staff['people'])
            ->unique('id')
            ->map(fn (User $user): string => $this->personName($user))
            ->values();
    }

    /**
     * One name per box; names past the last box share it.
     *
     * @param  Collection<int, string>  $names
     * @param  list<string>  $fields
     * @return array<string, string>
     */
    protected function spreadAcross(Collection $names, array $fields): array
    {
        $boxes = [];
        $last = count($fields) - 1;

        foreach ($fields as $index => $field) {
            $boxes[$field] = ($index === $last ? $names->slice($index) : $names->slice($index, 1))->implode('; ');
        }

        return $boxes;
    }

    /**
     * A row per person in a two-column table of role and name, split into
     * pages of the table's rows. A row without a role box puts the role
     * after the name.
     *
     * @param  Collection<int, array{role: ShiftRole, people: Collection<int, User>}>  $staffing
     * @param  list<array{0: string|null, 1: string}>  $rows  [role field, name field] per table row
     * @return list<array<string, string>>
     */
    protected function orgRows(Collection $staffing, array $rows): array
    {
        $entries = $staffing->flatMap(fn (array $staff) => $staff['people']->map(fn (User $user): array => [
            'role' => collect([$staff['role']->name, $staff['role']->tactical_callsign])
                ->filter()
                ->unique(fn (string $part) => mb_strtolower($part))
                ->implode(' / '),
            'name' => $this->personName($user),
        ]));

        return $entries->chunk(count($rows))
            ->map(fn (Collection $chunk): array => $chunk->values()->reduce(function (array $fields, array $entry, int $index) use ($rows): array {
                [$roleField, $nameField] = $rows[$index];

                if ($roleField === null) {
                    return [...$fields, $nameField => "{$entry['name']} ({$entry['role']})"];
                }

                return [...$fields, $roleField => $entry['role'], $nameField => $entry['name']];
            }, []))
            ->values()
            ->all();
    }

    /**
     * [role field, name field] pairs for rows numbered $from to $to.
     *
     * @return list<array{0: string, 1: string}>
     */
    protected function numberedRows(string $roleField, string $nameField, int $from, int $to): array
    {
        return array_map(fn (int $row): array => ["{$roleField}{$row}", "{$nameField}{$row}"], range($from, $to));
    }

    /**
     * ICS-213 General Message for one ICS-213 message.
     *
     * @return IcsForm
     */
    public function ics213(Message $message): array
    {
        $event = $message->eventConfiguration?->event;

        return [
            'template' => asset('forms/ics/ics-213.pdf'),
            'filename' => $this->filename('ics-213', ($event?->name ?? 'message').' '.$message->message_number),
            'pages' => [[
                '1 Incident Name Optional' => (string) $event?->name,
                '2 To Name and Position' => $this->joinNameAndPosition($message->addressee_name, $message->ics_to_position),
                '3 From Name and Position' => $this->joinNameAndPosition($message->signature, $message->ics_from_position),
                '4 Subject' => (string) $message->ics_subject,
                '5 Date' => $this->formatLocal($message->filed_at, self::DATE_FORMAT),
                '6 Time' => $this->formatLocal($message->filed_at, self::TIME_FORMAT),
                '7 Message' => (string) $message->message_text,
                '9 Reply' => (string) $message->ics_reply_text,
                '10 Replied by Name' => (string) $message->ics_reply_name,
                'PositionTitle_14' => (string) $message->ics_reply_position,
                'DateTime_14' => $this->formatLocal($message->ics_reply_date, self::DATETIME_FORMAT),
            ]],
        ];
    }

    /**
     * ICS-214 Activity Log for one person or one station: the first page
     * holds the header, up to eight resources assigned and the first
     * activity rows, and the rest go on FEMA's continuation page. A long
     * activity wraps onto the rows below it.
     *
     * @return IcsForm
     */
    public function ics214(EventConfiguration $config, User|Station $subject, ?User $preparedBy, ?OperationalPeriod $period = null): array
    {
        $event = $config->event;
        $period ??= $this->wholeEvent($config);
        $log = app(ActivityLogService::class);
        $preparedAt = $this->now()->format(self::DATETIME_FORMAT);

        // Each entry as its wrapped lines; only the first line carries the time.
        $entries = $log->entries($config, $subject, $period)
            ->map(fn (array $entry): array => collect(explode("\n", wordwrap($entry['text'], self::ACTIVITY_LINE_LENGTH, "\n", true)))
                ->map(fn (string $line, int $index): array => [
                    'at' => $index === 0 ? $this->formatLocal($entry['at'], self::DATETIME_FORMAT) : '',
                    'text' => $line,
                ])
                ->all())
            ->values();

        [$firstRows, $continuationPages] = $this->activityPages($entries);

        $firstPage = [
            '1 Incident Name_19' => (string) $event->name,
            ...$this->periodFields($period),
            ...$this->activityLogSubject($config, $subject, $period, $log),
            ...$this->activityLogResources($config, $subject, $period, $log),
            '8 Prepared by Name' => $this->personName($preparedBy),
            'PositionTitle_15' => 'Communications',
            'DateTime_15' => $preparedAt,
        ];

        foreach ($firstRows as $index => $row) {
            $number = $index + 1;
            $firstPage["DateTimeRow{$number}"] = $row['at'];
            $firstPage["Notable ActivitiesRow{$number}"] = $row['text'];
        }

        $continuationHeader = [
            '1 Incident Name_20' => (string) $event->name,
            ...$this->periodFields($period),
            '8 Prepared by Name_2' => $this->personName($preparedBy),
            'PositionTitle_16' => 'Communications',
            'DateTime_16' => $preparedAt,
        ];

        $continuations = array_map(function (array $rows) use ($continuationHeader): array {
            $page = $continuationHeader;

            foreach ($rows as $index => $row) {
                $number = $index + 1;
                // FEMA named the continuation page's first 24 rows with a "_2" suffix.
                $suffix = $number <= self::ACTIVITY_FIRST_PAGE_ROWS ? '_2' : '';
                $page["DateTimeRow{$number}{$suffix}"] = $row['at'];
                $page["Notable ActivitiesRow{$number}{$suffix}"] = $row['text'];
            }

            return $page;
        }, $continuationPages);

        $name = $subject instanceof User ? ($subject->call_sign ?: $this->personName($subject)) : $subject->name;

        return [
            'template' => asset('forms/ics/ics-214.pdf'),
            'filename' => $this->filename('ics-214', "{$event->name} {$name}"),
            'pages' => [$firstPage, ...$continuations],
            'layout' => [0, ...array_fill(0, count($continuations), 1)],
            'instructions_from' => 2,
        ];
    }

    /**
     * Lay wrapped activity entries out on the first page and then
     * continuation pages, moving an entry to the next page rather than
     * splitting its lines across two.
     *
     * @param  Collection<int, list<array{at: string, text: string}>>  $entries
     * @return array{0: list<array{at: string, text: string}>, 1: list<list<array{at: string, text: string}>>}
     */
    protected function activityPages(Collection $entries): array
    {
        $pages = [[]];
        $capacity = self::ACTIVITY_FIRST_PAGE_ROWS;

        foreach ($entries as $lines) {
            $current = count($pages) - 1;

            if (count($pages[$current]) + count($lines) > $capacity && $pages[$current] !== []) {
                $pages[] = [];
                $current++;
                $capacity = self::ACTIVITY_CONTINUATION_ROWS;
            }

            // An entry longer than a whole page still has to go somewhere.
            foreach ($lines as $line) {
                if (count($pages[$current]) === $capacity) {
                    $pages[] = [];
                    $current++;
                    $capacity = self::ACTIVITY_CONTINUATION_ROWS;
                }

                $pages[$current][] = $line;
            }
        }

        return [array_shift($pages), $pages];
    }

    /**
     * The ICS-214's name, position and home agency boxes.
     *
     * @return array<string, string>
     */
    protected function activityLogSubject(EventConfiguration $config, User|Station $subject, OperationalPeriod $period, ActivityLogService $log): array
    {
        if ($subject instanceof User) {
            return [
                '3 Name' => $this->personName($subject),
                '4 ICS Position' => $log->position($config, $subject, $period) ?: 'Communications',
                '5 Home Agency and Unit' => (string) $config->club_name,
            ];
        }

        return [
            '3 Name' => collect([$subject->name, $subject->tactical_callsign])
                ->filter()
                ->unique(fn (string $part) => mb_strtolower($part))
                ->implode(' / '),
            '4 ICS Position' => 'Communications',
            '5 Home Agency and Unit' => (string) $config->club_name,
        ];
    }

    /**
     * The ICS-214's "Resources Assigned" table: everyone on duty at a
     * station during the period. A person's own log leaves it blank.
     *
     * @return array<string, string>
     */
    protected function activityLogResources(EventConfiguration $config, User|Station $subject, OperationalPeriod $period, ActivityLogService $log): array
    {
        if ($subject instanceof User) {
            return [];
        }

        $operators = $log->stationOperators($subject, $period);
        $rows = self::ACTIVITY_RESOURCE_ROWS;
        $more = 0;

        if ($operators->count() > $rows) {
            $more = $operators->count() - ($rows - 1);
            $operators = $operators->take($rows - 1)->push(null);
        }

        $fields = [];

        foreach ($operators->values() as $index => $operator) {
            $number = $index + 1;
            // Only the first six rows carry FEMA's "_3" suffix on the name column.
            $nameField = $number <= 6 ? "NameRow{$number}_3" : "NameRow{$number}";

            $fields[$nameField] = $operator === null ? "and {$more} more" : $this->personName($operator);
            $fields["ICS PositionRow{$number}"] = $operator === null ? '' : 'Radio operator';
            $fields["Home Agency and UnitRow{$number}"] = $operator === null ? '' : (string) $config->club_name;
        }

        return $fields;
    }

    /**
     * Radio channels for the ICS-205: the talk-in frequency, then every
     * station with a frequency or tactical callsign. A station's remarks
     * carry its mode and where it is.
     *
     * @return Collection<int, array{function: string, name: string, assignment: string, rx: string, tx: string, tone: string, mode_letter: string, remarks: string}>
     */
    protected function channels(EventConfiguration $config): Collection
    {
        $channels = collect();

        if ($config->talk_in_frequency) {
            $frequency = $this->firstFrequency($config->talk_in_frequency);

            $channels->push([
                'function' => 'Talk-in',
                'name' => 'Talk-in',
                'assignment' => (string) $config->callsign,
                'rx' => $frequency,
                'tx' => $frequency,
                'tone' => '',
                'mode_letter' => '',
                'remarks' => $config->talk_in_frequency,
            ]);
        }

        $stations = $config->stations()
            ->where(fn ($query) => $query
                ->whereNotNull('rx_frequency')
                ->orWhereNotNull('tx_frequency')
                ->orWhereNotNull('tactical_callsign'))
            ->orderBy('name')
            ->get();

        return $channels->concat($stations->map(fn (Station $station): array => [
            'function' => 'Tactical',
            'name' => $station->name,
            'assignment' => (string) $station->tactical_callsign,
            'rx' => (string) $station->rx_frequency,
            'tx' => (string) ($station->tx_frequency ?: $station->rx_frequency),
            'tone' => (string) $station->tone,
            'mode_letter' => $this->modeLetter($station->comms_mode),
            'remarks' => collect([$station->comms_mode, $station->location])->filter()->implode(', '),
        ]))->values();
    }

    /**
     * The "Operational Period" date and time fields shared by the ICS-205
     * and ICS-205A.
     *
     * @return array<string, string>
     */
    protected function periodFields(OperationalPeriod $period): array
    {
        return [
            'Date From' => $this->formatLocal($period->start_time, self::DATE_FORMAT),
            'Date To' => $this->formatLocal($period->end_time, self::DATE_FORMAT),
            'Time From' => $this->formatLocal($period->start_time, self::TIME_FORMAT),
            'Time To' => $this->formatLocal($period->end_time, self::TIME_FORMAT),
        ];
    }

    /**
     * Limit a shift query to shifts that overlap a saved period.
     *
     * @param  Builder<Shift>  $query
     * @return Builder<Shift>
     */
    protected function shiftsInPeriod(Builder $query, OperationalPeriod $period): Builder
    {
        return $query->when($period->exists, fn (Builder $q) => $q
            ->where('shifts.start_time', '<', $period->end_time)
            ->where('shifts.end_time', '>', $period->start_time));
    }

    protected function wholeEvent(EventConfiguration $config): OperationalPeriod
    {
        return app(OperationalPeriodService::class)->wholeEvent($config);
    }

    /**
     * Split rows into form pages of $perPage rows, repeating the header on
     * each page. A form with no rows still gets one page.
     *
     * @param  array<string, string>  $header
     * @param  Collection<int, mixed>  $rows
     * @param  callable(mixed, int, int): array<string, string>  $rowFields  row item, row on the page (1-based), number across the form (1-based)
     * @param  int  $perPage  table rows on one page of the form
     * @return list<array<string, string>>
     */
    protected function paginate(array $header, Collection $rows, callable $rowFields, int $perPage = self::ROWS_PER_PAGE): array
    {
        if ($rows->isEmpty()) {
            return [$header];
        }

        return $rows->values()
            ->chunk($perPage)
            ->map(fn (Collection $chunk): array => array_merge($header, ...$chunk
                ->map(fn (mixed $item, int $index): array => $rowFields($item, $index % $perPage + 1, $index + 1))
                ->all()))
            ->values()
            ->all();
    }

    /**
     * ICS-205 mode column: A (analog), D (digital) or M (mixed).
     */
    protected function modeLetter(?string $mode): string
    {
        $mode = strtoupper(trim((string) $mode));

        if ($mode === '') {
            return '';
        }

        return in_array($mode, self::DIGITAL_MODES, true) ? 'D' : 'A';
    }

    /**
     * The first frequency in a free-text talk-in entry such as
     * "146.520 MHz simplex", or the whole text when it has none.
     */
    protected function firstFrequency(string $text): string
    {
        return preg_match('/\d+\.\d+/', $text, $matches) ? $matches[0] : $text;
    }

    protected function joinNameAndPosition(?string $name, ?string $position): string
    {
        return collect([$name, $position])->map(fn ($part) => trim((string) $part))->filter()->implode(', ');
    }

    /**
     * "First Last, CALLSIGN", or just the name without the callsign.
     */
    public function personName(?User $user, bool $withCallsign = true): string
    {
        if ($user === null) {
            return '';
        }

        $name = trim("{$user->first_name} {$user->last_name}");

        if (! $withCallsign) {
            return $name;
        }

        return collect([$name, $user->call_sign])->filter()->implode(', ');
    }

    /**
     * A time in the event's local zone, or '' when there is none.
     */
    protected function formatLocal(mixed $time, string $format): string
    {
        return $time ? toLocalTime($time)->format($format) : '';
    }

    protected function now(): Carbon
    {
        return toLocalTime(appNow());
    }

    protected function filename(string $form, string $name): string
    {
        return $form.'-'.Str::slug($name).'.pdf';
    }
}
