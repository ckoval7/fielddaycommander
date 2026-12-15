<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Http\Controllers;

use App\Models\BulletinScheduleEntry;
use App\Models\Dashboard;
use App\Models\EquipmentEvent;
use App\Models\Event;
use App\Services\DashboardService;
use App\Services\EventContextService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

class DashboardController extends Controller
{
    /**
     * Display the main dashboard for authenticated users,
     * or the public landing page for unauthenticated visitors.
     *
     * Shows the get-ready view for upcoming events, the widget dashboard
     * for active/grace-period events, or the no-event view when no events exist.
     */
    public function index(Request $request, EventContextService $eventContext, DashboardService $dashboardService): View
    {
        if (! Auth::check()) {
            return view('public-landing');
        }

        $event = $eventContext->getContextEvent();

        // Active or grace-period event — show the widget dashboard
        if ($event && ! $event->start_time?->isAfter(appNow())) {
            return $this->widgetDashboardView($request, $dashboardService);
        }

        return $this->preEventView($event);
    }

    /**
     * Show the get-ready view for a context event that hasn't started yet,
     * or for the next upcoming event, falling back to the no-event view.
     */
    protected function preEventView(?Event $event): View
    {
        $upcoming = $event ?? Event::upcoming()->orderBy('start_time')->first();

        return $upcoming
            ? $this->getReadyView($upcoming)
            : view('dashboard-no-event', ['upcomingEvents' => collect()]);
    }

    /**
     * Show the widget dashboard, loading a specific dashboard if requested
     * and falling back to the user's default.
     */
    protected function widgetDashboardView(Request $request, DashboardService $dashboardService): View
    {
        $user = Auth::user();

        $requestedId = $request->integer('dashboard');
        $dashboard = $requestedId
            ? Dashboard::query()->forUser($user)->find($requestedId)
            : null;

        $dashboard ??= $dashboardService->getDefaultDashboard($user);

        return view('dashboard.default', [
            'dashboard' => $dashboard,
            'widgets' => collect($dashboard->config),
        ]);
    }

    /**
     * Build and return the get-ready view for an upcoming event. A member's
     * home entry gets no setup checklist: the club sets up its own event.
     */
    protected function getReadyView(Event $event): View
    {
        $event->load('eventConfiguration');

        if ($event->isHomeEntry()) {
            return view('dashboard.get-ready', ['event' => $event, 'checklist' => []]);
        }

        $eventConfig = $event->eventConfiguration;
        $scheduleConfig = $event->scheduleConfiguration();
        $siteEventIds = $event->siblingEventIds();

        $user = Auth::user();

        $checklist = [
            [
                'label' => 'Event configuration created',
                'done' => $eventConfig !== null,
                'route' => $user->can('view-events') ? route('events.show', $event) : null,
            ],
            [
                'label' => 'Interest form opened',
                // Still done once the form is closed again, as long as people responded.
                // Linked events at one site share the primary event's interest form.
                'done' => $scheduleConfig !== null
                    && ($scheduleConfig->interest_form_enabled || $scheduleConfig->interests()->exists()),
                'route' => $user->can('manage-shifts') ? route('schedule.manage', ['tab' => 'interest']) : null,
            ],
            [
                'label' => 'Equipment inventoried',
                'done' => EquipmentEvent::query()->whereIn('event_id', $siteEventIds)->byOwner($user->id)->exists(),
                'route' => route('equipment.index'),
            ],
            [
                'label' => 'Stations set up',
                'done' => $eventConfig?->stations()->exists() ?? false,
                'route' => $user->can('view-stations') ? route('stations.index') : null,
            ],
            [
                'label' => 'Shifts scheduled',
                'done' => $scheduleConfig?->shifts()->exists() ?? false,
                'route' => $user->can('manage-shifts') ? route('schedule.manage') : null,
            ],
            [
                'label' => "{$event->nomenclature()->bulletinName} schedule set up",
                'done' => BulletinScheduleEntry::query()->whereIn('event_id', $siteEventIds)->exists(),
                'route' => route('events.w1aw-bulletin'),
            ],
        ];

        return view('dashboard.get-ready', [
            'event' => $event,
            'checklist' => $checklist,
        ]);
    }

    /**
     * Display the public landing page (always, regardless of auth state).
     */
    public function publicLanding(): View
    {
        return view('public-landing');
    }

    /** Display a public preset or an authenticated user's own TV dashboard. */
    public function tv(Request $request): Response|RedirectResponse
    {
        $query = $request->query();
        $custom = array_key_exists('dashboard', $query);
        if ($custom && ! $request->user()) {
            return redirect()->guest(route('login'))->header('Cache-Control', 'private, no-store');
        }

        $validator = Validator::make($query, [
            'dashboard' => ['sometimes', 'required', 'integer', 'min:1'],
            'columns' => ['sometimes', 'required', 'integer', 'between:1,12'],
            'theme' => ['sometimes', 'required', 'string', 'in:dark,light,auto'],
        ]);
        abort_if($validator->fails(), 422, $validator->errors()->first());
        $options = $validator->validated();

        if ($custom) {
            $dashboard = Dashboard::query()->forUser($request->user())->findOrFail($options['dashboard']);
            $tvConfig = [
                'title' => $dashboard->title,
                'description' => $dashboard->description,
                'layout_type' => $dashboard->layout_type,
                'widgets' => $dashboard->config,
            ];
        } else {
            $tvConfig = config('dashboard.default_dashboards.tv');
        }
        $columns = (int) ($options['columns'] ?? $tvConfig['columns'] ?? 6);
        $widgets = collect($tvConfig['widgets'])
            ->filter(fn (array $widget): bool => $widget['visible'] ?? true)
            ->sortBy('order')->values();

        // Sparse row-major placement: never backfill ahead of an earlier widget.
        $occupied = [];
        $cursor = 0;
        $rows = 1;
        $widgets = $widgets->map(function (array $widget) use ($columns, &$occupied, &$cursor, &$rows): array {
            $width = min($columns, max(1, (int) ($widget['col_span'] ?? 1)));
            $height = max(1, (int) ($widget['row_span'] ?? 1));
            while (true) {
                $row = intdiv($cursor, $columns);
                $col = $cursor % $columns;
                if ($col + $width <= $columns) {
                    for ($y = $row; $y < $row + $height; $y++) {
                        for ($x = $col; $x < $col + $width; $x++) {
                            if (isset($occupied[$y][$x])) {
                                $cursor++;

                                continue 3;
                            }
                        }
                    }
                    break;
                }
                $cursor += $columns - $col;
            }
            for ($y = $row; $y < $row + $height; $y++) {
                for ($x = $col; $x < $col + $width; $x++) {
                    $occupied[$y][$x] = true;
                }
            }
            $cursor += $width;
            $rows = max($rows, $row + $height);

            return [...$widget, 'col_span' => $width, 'row_span' => $height,
                'grid_column' => $col + 1, 'grid_row' => $row + 1];
        });

        $response = response()->view('dashboard.tv', [
            'title' => $tvConfig['title'],
            'description' => $tvConfig['description'],
            'layout_type' => $tvConfig['layout_type'],
            'widgets' => $widgets,
            'columns' => $columns,
            'rows' => $rows,
            'theme' => $options['theme'] ?? null,
            'kiosk' => $request->boolean('kiosk', false),
            'kioskShortcut' => strtolower((string) config('dashboard.kiosk.shortcut', 'f')),
            'showKioskHint' => (bool) config('dashboard.kiosk.show_exit_hint', true),
        ]);

        return $custom ? $response->header('Cache-Control', 'private, no-store') : $response;
    }
}
