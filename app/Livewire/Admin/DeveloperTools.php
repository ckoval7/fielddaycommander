<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Livewire\Admin;

use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\Event;
use App\Models\EventConfiguration;
use App\Models\OperatingSession;
use App\Models\Station;
use App\Models\User;
use App\Services\DatabaseSnapshotService;
use App\Services\DeveloperClockService;
use App\Services\ImageService;
use App\Services\RescoreService;
use App\Support\DeveloperMode;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Mary\Traits\Toast;
use RuntimeException;
use Spatie\Permission\Models\Role;

class DeveloperTools extends Component
{
    use Toast;

    private const string TEST_USER_CALLSIGN_PATTERN = 'TEST%';

    // Time Travel Properties
    public ?string $fakeDate = null;

    public ?string $fakeTime = null;

    public bool $timeFrozen = true;

    // Snapshot Properties
    public string $snapshotName = '';

    public string $snapshotDescription = '';

    // Selective Reset Properties
    public array $selectedTables = [];

    // Modal Properties
    public bool $showResetModal = false;

    public bool $showRestoreModal = false;

    public bool $showSelectiveResetModal = false;

    public ?string $selectedSnapshot = null;

    // Tab tracking
    public string $databaseTab = 'full-reset';

    // Test User Pool Properties
    public int $testUserCount = 10;

    public bool $showClearTestUsersModal = false;

    /**
     * Table categories for selective reset.
     *
     * @var array<string, array<int, string>>
     */
    protected array $tableCategories = [
        'contacts' => ['contacts', 'operating_sessions'],
        'guestbook' => ['guestbook_entries'],
        'equipment' => ['equipment_event', 'station_equipment'],
        'event_config' => ['event_configurations', 'event_bonuses'],
        'audit' => ['audit_logs'],
        'images' => ['images'],
    ];

    /**
     * Runs on every request (initial render and each action), so developer
     * tools stay unreachable whenever developer mode is off.
     */
    public function boot(): void
    {
        abort_unless(DeveloperMode::isEnabled(), 404);
    }

    public function mount(): void
    {
        abort_if(config('demo.enabled'), 404);

        Gate::authorize('manage-settings');

        $this->loadCurrentFakeTime();
    }

    public function render()
    {
        return view('livewire.admin.developer-tools', [
            'snapshots' => $this->snapshots,
            'tableCategoryOptions' => $this->getTableCategoryOptions(),
        ])->layout('layouts.app', ['title' => 'Developer Tools']);
    }

    /**
     * Load current fake time from the DeveloperClockService.
     */
    protected function loadCurrentFakeTime(): void
    {
        $clockService = app(DeveloperClockService::class);

        $fakeTime = $clockService->getFakeTime();
        if ($fakeTime !== null) {
            $this->fakeDate = $fakeTime->format('Y-m-d');
            $this->fakeTime = $fakeTime->format('H:i');
            $this->timeFrozen = $clockService->isFrozen();
        } else {
            $this->fakeDate = null;
            $this->fakeTime = null;
            $this->timeFrozen = true;
        }
    }

    /**
     * Get all snapshots from the DatabaseSnapshotService.
     */
    #[Computed]
    public function snapshots(): Collection
    {
        $snapshotService = app(DatabaseSnapshotService::class);

        return $snapshotService->listSnapshots();
    }

    /**
     * Get Field Day status preview based on the selected fake time.
     */
    #[Computed]
    public function fieldDayStatusPreview(): ?array
    {
        if ($this->fakeDate === null) {
            return null;
        }

        try {
            $selectedTime = $this->fakeTime
                ? Carbon::parse("{$this->fakeDate} {$this->fakeTime}")
                : Carbon::parse($this->fakeDate)->startOfDay();

            // Find event that would be active at the selected time
            $event = Event::query()
                ->excludingHomeEntries()
                ->where('start_time', '<=', $selectedTime)
                ->where('end_time', '>=', $selectedTime)
                ->orderBy('created_at', 'asc')
                ->first();

            if ($event === null) {
                return [
                    'status' => 'No Active Event',
                    'message' => 'No event is in progress at the selected time.',
                    'class' => 'badge-warning',
                ];
            }

            return $this->buildStatusPreview($selectedTime, $event);
        } catch (\Exception $e) {
            return [
                'status' => 'Error',
                'message' => 'Unable to calculate status',
                'class' => 'badge-error',
            ];
        }
    }

    /**
     * Build the status preview array for a given time and event.
     *
     * @return array{status: string, message: string, class: string}
     */
    protected function buildStatusPreview(Carbon $selectedTime, Event $event): array
    {
        $startTime = Carbon::parse($event->start_time);
        $endTime = Carbon::parse($event->end_time);

        if ($selectedTime->lt($startTime)) {
            $diff = $selectedTime->diff($startTime);

            return [
                'status' => 'UPCOMING',
                'message' => "Event starts in {$diff->days}d {$diff->h}h {$diff->i}m",
                'class' => 'badge-info',
            ];
        }

        if ($selectedTime->between($startTime, $endTime)) {
            $elapsed = $startTime->diff($selectedTime);
            $remaining = $selectedTime->diff($endTime);

            return [
                'status' => 'IN PROGRESS',
                'message' => "Elapsed: {$elapsed->h}h {$elapsed->i}m | Remaining: {$remaining->days}d {$remaining->h}h {$remaining->i}m",
                'class' => 'badge-success',
            ];
        }

        $endedAgo = $endTime->diff($selectedTime);

        return [
            'status' => 'ENDED',
            'message' => "Event ended {$endedAgo->days}d {$endedAgo->h}h ago",
            'class' => 'badge-error',
        ];
    }

    /**
     * Get table category options for the selective reset form.
     *
     * @return array<int, array{id: string, name: string, tables: string}>
     */
    protected function getTableCategoryOptions(): array
    {
        return [
            ['id' => 'contacts', 'name' => 'Contacts & Sessions', 'tables' => 'contacts, operating_sessions'],
            ['id' => 'guestbook', 'name' => 'Guestbook Entries', 'tables' => 'guestbook_entries'],
            ['id' => 'equipment', 'name' => 'Equipment Assignments', 'tables' => 'equipment_event, station_equipment'],
            ['id' => 'event_config', 'name' => 'Event Configurations', 'tables' => 'event_configurations, event_bonuses'],
            ['id' => 'audit', 'name' => 'Audit Logs', 'tables' => 'audit_logs'],
            ['id' => 'images', 'name' => 'Images', 'tables' => 'images'],
        ];
    }

    // =====================
    // Time Travel Methods
    // =====================

    /**
     * Set the fake time using the DeveloperClockService.
     */
    public function setTime(): void
    {
        if ($this->fakeDate === null) {
            $this->error('Please select a date.');

            return;
        }

        try {
            $clockService = app(DeveloperClockService::class);

            $dateTimeString = $this->fakeTime
                ? "{$this->fakeDate} {$this->fakeTime}"
                : "{$this->fakeDate} 00:00";

            $time = Carbon::parse($dateTimeString);

            $clockService->setFakeTime($time, $this->timeFrozen);

            AuditLog::log(
                action: 'developer.time_travel.set',
                userId: auth()->id(),
                newValues: [
                    'fake_time' => $time->toIso8601String(),
                    'frozen' => $this->timeFrozen,
                ]
            );

            $this->success(
                "Time set to {$time->format('M j, Y g:i A')}",
                $this->timeFrozen ? 'Time is frozen' : 'Time is flowing'
            );
        } catch (\Exception $e) {
            $this->reportFailure('Failed to set time', $e);
        }
    }

    /**
     * Clear the fake time override.
     */
    public function clearTime(): void
    {
        try {
            $clockService = app(DeveloperClockService::class);
            $clockService->clearFakeTime();

            $this->fakeDate = null;
            $this->fakeTime = null;
            $this->timeFrozen = true;

            AuditLog::log(
                action: 'developer.time_travel.clear',
                userId: auth()->id()
            );

            $this->success('Time override cleared', 'Using real system time');
        } catch (\Exception $e) {
            $this->reportFailure('Failed to clear time', $e);
        }
    }

    // =====================
    // Database Methods
    // =====================

    /**
     * Show confirmation modal for full database reset.
     */
    public function confirmFullReset(): void
    {
        $this->showResetModal = true;
    }

    /**
     * Perform full database reset (migrate:fresh --seed).
     */
    public function fullReset(): void
    {
        try {
            AuditLog::log(
                action: 'developer.database.full_reset',
                userId: auth()->id(),
                isCritical: true
            );

            Artisan::call('migrate:fresh', [
                '--seed' => true,
                '--force' => true,
            ]);

            $this->showResetModal = false;

            // Redirect to home since user session may be invalid
            $this->success('Database reset complete', redirectTo: '/');
        } catch (\Exception $e) {
            $this->reportFailure('Database reset failed', $e);
        }
    }

    /**
     * Show confirmation modal for selective reset.
     */
    public function confirmSelectiveReset(): void
    {
        if (empty($this->selectedTables)) {
            $this->error('Please select at least one category to reset.');

            return;
        }

        $this->showSelectiveResetModal = true;
    }

    /**
     * Perform selective table reset.
     */
    public function selectiveReset(): void
    {
        if (empty($this->selectedTables)) {
            $this->error('No tables selected for reset.');

            return;
        }

        try {
            $tablesToTruncate = [];

            foreach ($this->selectedTables as $category) {
                if (isset($this->tableCategories[$category])) {
                    $tablesToTruncate = array_merge(
                        $tablesToTruncate,
                        $this->tableCategories[$category]
                    );
                }
            }

            $tablesToTruncate = array_unique($tablesToTruncate);

            Schema::withoutForeignKeyConstraints(function () use ($tablesToTruncate): void {
                foreach ($tablesToTruncate as $table) {
                    DB::table($table)->truncate();
                }
            });

            AuditLog::log(
                action: 'developer.database.selective_reset',
                userId: auth()->id(),
                newValues: [
                    'categories' => $this->selectedTables,
                    'tables' => $tablesToTruncate,
                ],
                isCritical: true
            );

            $this->selectedTables = [];
            $this->showSelectiveResetModal = false;

            $this->success(
                'Tables reset',
                'Cleared: '.implode(', ', $tablesToTruncate)
            );
        } catch (\Exception $e) {
            $this->reportFailure('Selective reset failed', $e);
        }
    }

    /**
     * Create a new database snapshot.
     */
    public function createSnapshot(): void
    {
        if (empty($this->snapshotName)) {
            $this->error('Please enter a snapshot name.');

            return;
        }

        try {
            $snapshotService = app(DatabaseSnapshotService::class);

            $filename = $snapshotService->createSnapshot(
                $this->snapshotName,
                $this->snapshotDescription ?: null
            );

            AuditLog::log(
                action: 'developer.snapshot.create',
                userId: auth()->id(),
                newValues: [
                    'filename' => $filename,
                    'name' => $this->snapshotName,
                    'description' => $this->snapshotDescription,
                ]
            );

            $this->snapshotName = '';
            $this->snapshotDescription = '';

            // Clear the computed property cache
            unset($this->snapshots);

            $this->success('Snapshot created', $filename);
        } catch (RuntimeException $e) {
            $this->reportFailure('Snapshot creation failed', $e);
        }
    }

    /**
     * Show confirmation modal for snapshot restore.
     */
    public function confirmRestore(string $filename): void
    {
        $this->selectedSnapshot = $filename;
        $this->showRestoreModal = true;
    }

    /**
     * Restore a database snapshot.
     */
    public function restoreSnapshot(): void
    {
        if ($this->selectedSnapshot === null) {
            $this->error('No snapshot selected.');

            return;
        }

        try {
            $snapshotService = app(DatabaseSnapshotService::class);
            $snapshotService->restoreSnapshot($this->selectedSnapshot);

            AuditLog::log(
                action: 'developer.snapshot.restore',
                userId: auth()->id(),
                newValues: ['filename' => $this->selectedSnapshot],
                isCritical: true
            );

            $this->showRestoreModal = false;
            $this->selectedSnapshot = null;

            $this->success('Snapshot restored', redirectTo: '/');
        } catch (RuntimeException $e) {
            $this->reportFailure('Snapshot restore failed', $e);
        }
    }

    /**
     * Delete a database snapshot.
     */
    public function deleteSnapshot(string $filename): void
    {
        try {
            $snapshotService = app(DatabaseSnapshotService::class);
            $snapshotService->deleteSnapshot($filename);

            AuditLog::log(
                action: 'developer.snapshot.delete',
                userId: auth()->id(),
                newValues: ['filename' => $filename]
            );

            // Clear the computed property cache
            unset($this->snapshots);

            $this->success('Snapshot deleted', $filename);
        } catch (\Exception $e) {
            $this->reportFailure('Failed to delete snapshot', $e);
        }
    }

    // =====================
    // Test User Pool Methods
    // =====================

    /**
     * Check if test user pool exists.
     */
    public function testUserPoolExists(): bool
    {
        return User::where('call_sign', 'LIKE', self::TEST_USER_CALLSIGN_PATTERN)->exists();
    }

    /**
     * Get count of test users in the pool.
     */
    public function getTestUserPoolCount(): int
    {
        return User::where('call_sign', 'LIKE', self::TEST_USER_CALLSIGN_PATTERN)->count();
    }

    /**
     * Generate test user callsign with TEST{n}{AA-ZZ} pattern.
     * Sequential: TEST1AA, TEST2AB, TEST3AC, ..., TEST26AZ, TEST27BA, etc.
     */
    protected function generateTestCallsign(int $index): string
    {
        // Number starts at 1
        $number = $index + 1;

        // Calculate letter suffix: AA, AB, AC, ..., AZ, BA, BB, ..., ZZ
        // Using base-26 system for letters
        $firstLetter = chr(65 + intdiv($index, 26)); // A-Z (for every 26 users)
        $secondLetter = chr(65 + ($index % 26)); // A-Z (cycles through A-Z)

        return "TEST{$number}{$firstLetter}{$secondLetter}";
    }

    /**
     * Initialize test user pool with specified count.
     */
    public function initializeTestUsers(int $count): void
    {
        if ($count < 3 || $count > 50) {
            $this->error('Invalid count', 'Count must be between 3 and 50');

            return;
        }

        try {
            $operatorRole = Role::where('name', 'Operator')->first();

            if ($operatorRole === null) {
                $this->error('Role not found', 'Operator role does not exist');

                return;
            }

            $usersCreated = 0;

            for ($i = 0; $i < $count; $i++) {
                $callsign = $this->generateTestCallsign($i);
                $email = strtolower($callsign).'@example.test';

                $user = User::create([
                    'call_sign' => $callsign,
                    'first_name' => 'Test',
                    'last_name' => 'User',
                    'email' => $email,
                    'password' => 'password',
                ]);

                $user->assignRole($operatorRole);
                $usersCreated++;
            }

            AuditLog::log(
                action: 'developer.test_users.initialize',
                userId: auth()->id(),
                newValues: ['count' => $usersCreated]
            );

            $this->success(
                'Test user pool created',
                "{$usersCreated} test users initialized"
            );
        } catch (\Exception $e) {
            $this->reportFailure('Failed to initialize test users', $e);
        }
    }

    /**
     * Show confirmation modal for clearing test users.
     */
    public function confirmClearTestUsers(): void
    {
        $this->showClearTestUsersModal = true;
    }

    /**
     * Permanently remove the test users, their contacts and operating
     * sessions, then rescore every event those contacts were logged in.
     */
    public function clearTestUsers(RescoreService $rescorer, ImageService $images): void
    {
        try {
            $userIds = User::withTrashed()
                ->where('call_sign', 'LIKE', self::TEST_USER_CALLSIGN_PATTERN)
                ->pluck('id')
                ->all();

            if ($userIds === []) {
                $this->info('No test users to clear');

                return;
            }

            $imagePaths = [];
            $eventConfigIds = DB::transaction(function () use ($userIds, &$imagePaths): array {
                return $this->purgeTestUsers($userIds, $imagePaths);
            });

            foreach ($imagePaths as $path) {
                $images->delete($path, dirname($path).'/'.pathinfo($path, PATHINFO_FILENAME).'_thumb.jpg');
            }

            foreach (Event::whereIn('id', EventConfiguration::whereIn('id', $eventConfigIds)->pluck('event_id'))->get() as $event) {
                $rescorer->rescoreEvent($event);
            }

            $count = count($userIds);

            AuditLog::log(
                action: 'developer.test_users.clear',
                userId: auth()->id(),
                newValues: ['count' => $count]
            );

            $this->showClearTestUsersModal = false;

            $this->success(
                'Test user pool cleared',
                "{$count} test users deleted"
            );
        } catch (\Exception $e) {
            $this->reportFailure('Failed to clear test users', $e);
        }
    }

    /**
     * Delete the given users for good, along with everything that would
     * otherwise block the delete or be left pointing at them.
     *
     * Contacts and sessions are removed outright (soft-deleted ones too).
     * Rows another user owns that merely mention a test user keep their
     * data and lose the reference. Tables whose foreign key already cascades
     * or nulls on delete (user_invitations, dashboards, adif_imports, audit
     * logs, equipment owners and so on) are left to the database.
     *
     * @param  array<int, int>  $userIds
     * @param  array<int, string>  $imagePaths  Filled with the storage paths of deleted images, for the caller to remove once the transaction commits
     * @return array<int, int> Event configuration ids that lost contacts
     */
    protected function purgeTestUsers(array $userIds, array &$imagePaths = []): array
    {
        $sessionIds = DB::table('operating_sessions')->whereIn('operator_user_id', $userIds)->pluck('id');

        $contacts = fn () => DB::table('contacts')->where(function ($query) use ($userIds, $sessionIds): void {
            $query->whereIn('logger_user_id', $userIds)
                ->orWhereIn('operating_session_id', $sessionIds);
        });

        $eventConfigIds = $contacts()->distinct()->pluck('event_configuration_id')->all();

        // Contacts reference sessions and users with restrict or cascade keys;
        // duplicate_of_contact_id, adif_import_records and adif_imports null out.
        $contacts()->delete();
        DB::table('operating_sessions')->whereIn('id', $sessionIds)->delete();

        $imagePaths = DB::table('images')->whereIn('uploaded_by_user_id', $userIds)->pluck('storage_path')->all();

        // Restrict keys on rows the test users own.
        foreach (['messages' => 'user_id', 'shift_assignments' => 'user_id', 'w1aw_bulletins' => 'user_id', 'images' => 'uploaded_by_user_id'] as $table => $column) {
            DB::table($table)->whereIn($column, $userIds)->delete();
        }

        // Restrict keys on rows that should survive: drop the reference.
        foreach ([
            ['messages', 'sent_by_user_id'],
            ['shift_assignments', 'confirmed_by_user_id'],
            ['event_bonuses', 'claimed_by_user_id'],
            ['event_bonuses', 'verified_by_user_id'],
            ['contacts', 'gota_coach_user_id'],
        ] as [$table, $column]) {
            DB::table($table)->whereIn($column, $userIds)->update([$column => null]);
        }

        // Can't be empty, so reassign it to the person clearing the pool.
        DB::table('event_configurations')
            ->whereIn('created_by_user_id', $userIds)
            ->update(['created_by_user_id' => auth()->id()]);

        // Tables with no foreign key.
        DB::table('sessions')->whereIn('user_id', $userIds)->delete();
        DB::table('model_has_roles')->where('model_type', (new User)->getMorphClass())->whereIn('model_id', $userIds)->delete();
        DB::table('model_has_permissions')->where('model_type', (new User)->getMorphClass())->whereIn('model_id', $userIds)->delete();
        DB::table('notifications')->where('notifiable_type', (new User)->getMorphClass())->whereIn('notifiable_id', $userIds)->delete();

        User::withTrashed()->whereIn('id', $userIds)->forceDelete();

        return $eventConfigIds;
    }

    // =====================
    // Quick Actions
    // =====================

    /**
     * Validate prerequisites for seeding test contacts.
     *
     * @return array{title: string, message: string}|null Error details, or null if all prerequisites met
     */
    protected function validateSeedPrerequisites(): ?array
    {
        if (! $this->testUserPoolExists()) {
            return ['title' => 'Test user pool required', 'message' => 'Please initialize the test user pool before seeding contacts.'];
        }

        $event = Event::active()->first();
        if ($event === null) {
            return ['title' => 'No active event', 'message' => 'No event is currently in progress based on date range.'];
        }

        if ($event->eventConfiguration === null) {
            return ['title' => 'No event configuration', 'message' => 'The active event does not have a configuration yet.'];
        }

        if (Station::count() === 0) {
            return ['title' => 'No stations configured', 'message' => 'Please create at least one station before seeding test contacts.'];
        }

        return null;
    }

    /**
     * Seed test contacts for the active event.
     */
    public function seedTestContacts(): void
    {
        try {
            $prerequisiteError = $this->validateSeedPrerequisites();
            if ($prerequisiteError !== null) {
                $this->error($prerequisiteError['title'], $prerequisiteError['message']);

                return;
            }

            $event = Event::active()->first();
            $eventConfig = $event->eventConfiguration;
            $stations = Station::all();

            // Get all test users from the pool
            $testUserPool = User::where('call_sign', 'LIKE', self::TEST_USER_CALLSIGN_PATTERN)->get();
            $poolSize = $testUserPool->count();

            // Calculate random subset: min(3, pool_size) to min(10, pool_size)
            $minUsers = min(3, $poolSize);
            $maxUsers = min(10, $poolSize);
            $userCount = rand($minUsers, $maxUsers);

            // Randomly select users from the pool
            $users = $testUserPool->random($userCount);

            // Create one operating session per user, using random existing stations
            $sessions = $users->map(fn ($user) => OperatingSession::factory()->create([
                'station_id' => $stations->random()->id,
                'operator_user_id' => $user->id,
            ]));

            // Create 50 test contacts, distributed among the users/sessions
            $contactsPerUser = intdiv(50, $userCount);
            $remainingContacts = 50 % $userCount;

            // Calculate event time window in seconds for random QSO times
            $eventStart = Carbon::parse($event->start_time);
            $eventEnd = Carbon::parse($event->end_time);
            $eventDurationSeconds = $eventStart->diffInSeconds($eventEnd);

            foreach ($users as $index => $user) {
                $contactCount = $contactsPerUser + ($index < $remainingContacts ? 1 : 0);

                // Create contacts with varied QSO times within the event window
                for ($i = 0; $i < $contactCount; $i++) {
                    // Random time offset within event duration
                    $randomOffset = rand(0, $eventDurationSeconds);
                    $qsoTime = $eventStart->copy()->addSeconds($randomOffset);

                    Contact::factory()->create([
                        'event_configuration_id' => $eventConfig->id,
                        'logger_user_id' => $user->id,
                        'operating_session_id' => $sessions[$index]->id,
                        'qso_time' => $qsoTime,
                    ]);
                }
            }

            AuditLog::log(
                action: 'developer.quick_action.seed_contacts',
                userId: auth()->id(),
                newValues: [
                    'contact_count' => 50,
                    'user_count' => $userCount,
                    'event_configuration_id' => $eventConfig->id,
                ]
            );

            $this->success('Test contacts created', "50 contacts added by {$userCount} users to the active event");
        } catch (\Exception $e) {
            $this->reportFailure('Failed to seed contacts', $e);
        }
    }

    /**
     * Fast-forward to the next upcoming event.
     */
    public function fastForwardToNextEvent(): void
    {
        try {
            $now = appNow();

            // Find the next upcoming event (start_time > now)
            $nextEvent = Event::query()
                ->excludingHomeEntries()
                ->where('start_time', '>', $now)
                ->orderBy('start_time', 'asc')
                ->first();

            if ($nextEvent === null) {
                $this->error('No upcoming events', 'There are no future events to fast-forward to.');

                return;
            }

            $clockService = app(DeveloperClockService::class);
            $eventStartTime = Carbon::parse($nextEvent->start_time);

            // Set fake time to the event's start time (frozen by default)
            $clockService->setFakeTime($eventStartTime, frozen: true);

            // Update the component properties to reflect the change
            $this->fakeDate = $eventStartTime->format('Y-m-d');
            $this->fakeTime = $eventStartTime->format('H:i');
            $this->timeFrozen = true;

            AuditLog::log(
                action: 'developer.quick_action.fast_forward_event',
                userId: auth()->id(),
                newValues: [
                    'event_id' => $nextEvent->id,
                    'event_name' => $nextEvent->name,
                    'start_time' => $eventStartTime->toIso8601String(),
                ]
            );

            $this->success(
                'Fast-forwarded to next event',
                "Time set to {$nextEvent->name} start: {$eventStartTime->format('M j, Y g:i A')}"
            );
        } catch (\Exception $e) {
            $this->reportFailure('Fast-forward failed', $e);
        }
    }

    /**
     * Clear all application caches.
     */
    public function clearCaches(): void
    {
        try {
            Artisan::call('optimize:clear');
            $output = Artisan::output();

            AuditLog::log(
                action: 'developer.quick_action.clear_caches',
                userId: auth()->id()
            );

            $this->success('Caches cleared', trim($output) ?: 'All caches have been cleared');
        } catch (\Exception $e) {
            $this->reportFailure('Failed to clear caches', $e);
        }
    }

    /**
     * Log a failure with full detail and show the user a generic message, so
     * process output and exception text never reach the browser.
     */
    protected function reportFailure(string $title, \Throwable $exception): void
    {
        report($exception);

        $this->error($title, 'Check the application log for details.');
    }
}
