{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later
--}}
{{-- The leave-page warning lives on this always-present root, not on the edit
     toolbar: the toolbar disappears on Cancel before any "editing ended" event
     reaches it, which left the warning armed after editing was over. It checks
     the real state when the visitor tries to leave instead. --}}
<div
    x-data="{
        hasUnsavedChanges() {
            if (!$wire.editMode) {
                return false;
            }

            const layoutChanged = JSON.stringify($wire.widgets) !== JSON.stringify($wire.originalWidgets);
            const titleChanged = ($wire.title ?? '') !== ($wire.originalTitle ?? '');
            const descriptionChanged = ($wire.description ?? '') !== ($wire.originalDescription ?? '');

            return layoutChanged || titleChanged || descriptionChanged;
        },
    }"
    x-on:beforeunload.window="if (hasUnsavedChanges()) { $event.preventDefault(); $event.returnValue = ''; }"
>
    {{-- Edit Toolbar Banner --}}
    @if($editMode)
        <div class="bg-info/10 border border-info/30 rounded-lg p-4 mb-4"
             x-data="{
                 // Ctrl+Z / Cmd+Z undoes the last layout change. Text fields and
                 // open dialogs keep the browser's own undo.
                 undoShortcut(event) {
                     const isUndo = (event.ctrlKey || event.metaKey) && !event.shiftKey && !event.altKey
                         && event.key.toLowerCase() === 'z';

                     if (!isUndo || event.target.closest('input, textarea, select, [contenteditable]')
                         || document.querySelector('dialog[open]')) {
                         return;
                     }

                     event.preventDefault();
                     $wire.undo();
                 },
             }"
             x-on:keydown.window="undoShortcut($event)"
        >
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex items-center gap-2 text-info">
                    <x-icon name="phosphor-note-pencil" class="w-5 h-5" />
                    <span class="font-medium text-sm">Editing dashboard</span>
                    <span class="text-xs text-base-content/60 hidden sm:inline">Drag to reorder. Use widget controls to configure.</span>
                </div>

                <div class="flex flex-wrap gap-2 flex-shrink-0">
                    <x-button
                        label="Add Widget"
                        icon="phosphor-plus"
                        class="btn-outline btn-sm min-h-[2.75rem] sm:min-h-[1.75rem]"
                        wire:click="openWidgetPicker"
                    />
                    <x-button
                        label="Undo"
                        icon="phosphor-arrow-counter-clockwise"
                        class="btn-ghost btn-sm min-h-[2.75rem] sm:min-h-[1.75rem]"
                        wire:click="undo"
                        :disabled="! $this->canUndo()"
                        title="Undo last layout change (Ctrl+Z or Cmd+Z)" aria-label="Undo last layout change (Ctrl+Z or Cmd+Z)"
                        aria-keyshortcuts="Control+Z Meta+Z"
                        spinner="undo"
                    />
                    <x-button
                        label="Save Dashboard"
                        icon="phosphor-check"
                        class="btn-primary btn-sm min-h-[2.75rem] sm:min-h-[1.75rem]"
                        wire:click="saveLayout"
                        spinner="saveLayout"
                    />
                    <x-button
                        label="Cancel"
                        icon="phosphor-x"
                        class="btn-ghost btn-sm min-h-[2.75rem] sm:min-h-[1.75rem]"
                        wire:click="cancelEdit"
                        spinner="cancelEdit"
                    />
                </div>
            </div>

            {{-- Inline Title/Description Editing --}}
            <div class="mt-3 grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <x-input
                        wire:model="title"
                        autocapitalize="words"
                        placeholder="Dashboard name"
                        icon="phosphor-pencil-simple"
                        class="input-sm"
                        maxlength="255"
                    />
                    @error('title')
                        <span class="text-error text-xs mt-1">{{ $message }}</span>
                    @enderror
                </div>
                <div>
                    <x-input
                        wire:model="description"
                        autocapitalize="sentences"
                        placeholder="Description (optional)"
                        icon="phosphor-file-text"
                        class="input-sm"
                        maxlength="1000"
                    />
                    @error('description')
                        <span class="text-error text-xs mt-1">{{ $message }}</span>
                    @enderror
                </div>
            </div>
        </div>
    @endif

    {{-- Live Widget Grid (always rendered — overlays added in edit mode) --}}
    @if($widgets->isNotEmpty())
        <div
            x-data="dashboardSortable($wire, @js($this->widgetIds))"
            @widgets-reordered.window="resetOrder($event.detail.widgetIds)"
            @edit-mode-changed.window="setEnabled($event.detail.enabled)"
            x-init="setEnabled(@js($editMode))"
            wire:key="editor-sortable-{{ $dashboard->id }}"
            class="@container"
        >
            {{-- Screen reader live region --}}
            <div aria-live="polite" aria-atomic="true" class="sr-only" x-text="announceMessage"></div>

            <ul
                x-bind="sortableContainer"
                class="grid grid-cols-1 sm:grid-cols-2 @3xl:grid-cols-3 grid-flow-row-dense gap-5 widget-grid isolate"
                style="grid-auto-rows: 90px;"
            >
                @foreach($widgets as $index => $widget)
                    @php
                        $isVisible = $widget['visible'] ?? true;
                        $isHiddenForEvent = $this->isHiddenForEvent($widget);
                        $isShown = $isVisible && ! $isHiddenForEvent;
                        // Older dashboards may have saved spans wider than the grid allows.
                        $colSpan = min($widget['col_span'] ?? 1, \App\Services\DashboardService::MAX_COL_SPAN);
                        $rowSpan = $widget['row_span'] ?? \App\Services\DashboardService::MIN_ROW_SPAN;
                        $componentKey = $this->widgetComponentKey($widget);
                        // Never span more columns than the grid has at the current width,
                        // or the grid grows an implicit column and every widget reflows.
                        $spanClasses = match($colSpan) {
                            2 => 'sm:col-span-2',
                            3 => 'sm:col-span-2 @3xl:col-span-3',
                            default => '',
                        };
                        $rowSpanClasses = match($rowSpan) {
                            2 => 'row-span-2',
                            3 => 'row-span-3',
                            4 => 'row-span-4',
                            5 => 'row-span-5',
                            6 => 'row-span-6',
                            default => 'row-span-2',
                        };
                    @endphp
                    <li
                        class="widget-item relative animate-fade-in {{ $spanClasses }} {{ $rowSpanClasses }} {{ !$isShown && $editMode ? 'opacity-40' : '' }} {{ !$isShown && !$editMode ? 'hidden' : '' }} {{ $editMode ? 'ring-2 ring-base-300 rounded-lg' : '' }} list-none"
                        :tabindex="enabled ? '0' : '-1'"
                        :draggable="String(enabled)"
                        :aria-grabbed="keyboardGrabbedIndex === {{ $index }} ? 'true' : 'false'"
                        :class="sortableItemClasses({{ $index }})"
                        :style="previewStyle(@js($widget['id']))"
                        x-on:dragstart="dragStart($event, {{ $index }})"
                        x-on:dragover.prevent="dragOver($event, {{ $index }})"
                        x-on:dragenter.prevent="dragEnter($event, {{ $index }})"
                        x-on:dragleave="dragLeave($event, {{ $index }})"
                        x-on:dragend="dragEnd()"
                        x-on:touchstart.passive="touchStart($event, {{ $index }})"
                        x-on:keydown="keyDown($event, {{ $index }})"
                        data-widget-id="{{ $widget['id'] }}"
                        @if($isHiddenForEvent) title="{{ $this->isScoredEvent ? 'Shown only for unscored events' : 'Shown only for scored events' }}" @endif
                        wire:key="widget-{{ $widget['id'] }}"
                        x-data="{ updating: false, showSizePicker: false }"
                        x-on:widget-updating.window="if ($event.detail.widgetId === '{{ $widget['id'] }}') updating = true"
                        x-on:widget-updated.window="if ($event.detail.widgetId === '{{ $widget['id'] }}') { updating = false; $el.classList.add('widget-pulse'); setTimeout(() => $el.classList.remove('widget-pulse'), 600); }"
                    >
                        {{-- Edit Mode Controls: a compact toolbar pinned to the top-right corner so it
                             covers as little of the widget as possible. --}}
                        <div
                            x-show="editMode"
                            x-transition:enter="transition ease-out duration-150"
                            x-transition:enter-start="opacity-0 -translate-y-1"
                            x-transition:enter-end="opacity-100 translate-y-0"
                            class="absolute top-2 right-2 z-20 max-w-[calc(100%-1rem)] bg-base-300/90 backdrop-blur-sm rounded-lg border border-base-content/10 shadow-md px-2 py-1"
                            x-cloak
                        >
                            <div class="flex items-center justify-between gap-2">
                                {{-- Drag Handle + Label --}}
                                <div class="flex items-center gap-2 min-w-0 cursor-grab active:cursor-grabbing">
                                    <x-icon name="phosphor-list" class="w-5 h-5 text-base-content/50 flex-shrink-0" />
                                    <span class="text-xs font-medium truncate max-w-[9rem] text-base-content/80">
                                        {{ config("dashboard.widget_types.{$widget['type']}.name", ucfirst($widget['type'])) }}
                                    </span>
                                </div>

                                {{-- Action Buttons --}}
                                <div class="flex items-center gap-1 flex-shrink-0">
                                    {{-- Size Picker Toggle --}}
                                    <div class="relative">
                                        <button
                                            @click.stop="showSizePicker = !showSizePicker"
                                            :aria-expanded="showSizePicker.toString()"
                                            class="btn btn-ghost btn-xs btn-square"
                                            title="Resize widget" aria-label="Resize widget"
                                        >
                                            <x-icon name="phosphor-arrows-out" class="w-4 h-4" />
                                        </button>

                                        {{-- Size Picker Popover --}}
                                        <div
                                            x-show="showSizePicker"
                                            @click.outside="showSizePicker = false"
                                            @keydown.escape="showSizePicker = false"
                                            x-transition
                                            x-cloak
                                            class="absolute right-0 top-full mt-1 z-30 bg-base-100 border border-base-300 rounded-lg shadow-lg p-3 min-w-[180px]"
                                        >
                                            <div class="mb-3">
                                                <p class="text-xs font-medium text-base-content/60 mb-2">Width (columns)</p>
                                                <div class="flex gap-1">
                                                    @foreach(range(1, \App\Services\DashboardService::MAX_COL_SPAN) as $c)
                                                        <button
                                                            wire:click="resizeWidget('{{ $widget['id'] }}', {{ $c }}, {{ $rowSpan }})"
                                                            aria-label="{{ $c }} {{ Str::plural('column', $c) }}"
                                                            aria-pressed="{{ $colSpan === $c ? 'true' : 'false' }}"
                                                            @click="showSizePicker = false"
                                                            class="btn btn-xs flex-1 {{ $colSpan === $c ? 'btn-primary' : 'btn-ghost' }}"
                                                        >
                                                            {{ $c }}
                                                        </button>
                                                    @endforeach
                                                </div>
                                                <p class="sm:hidden text-xs text-base-content/60 mt-1">Phones always show one column.</p>
                                            </div>
                                            <p class="text-xs font-medium text-base-content/60 mb-2">Height</p>
                                            <div class="flex gap-1">
                                                @foreach([['Short', 2], ['Medium', 3], ['Tall', 6]] as [$label, $r])
                                                    <button
                                                        aria-pressed="{{ $rowSpan === $r ? 'true' : 'false' }}"
                                                        wire:click="resizeWidget('{{ $widget['id'] }}', {{ $colSpan }}, {{ $r }})"
                                                        @click="showSizePicker = false"
                                                        class="btn btn-xs flex-1 {{ $rowSpan === $r ? 'btn-primary' : 'btn-ghost' }}"
                                                    >
                                                        {{ $label }}
                                                    </button>
                                                @endforeach
                                            </div>
                                        </div>
                                    </div>

                                    {{-- Configure --}}
                                    <button
                                        wire:click="configureWidget('{{ $widget['id'] }}')"
                                        class="btn btn-ghost btn-xs btn-square"
                                        title="Configure widget" aria-label="Configure widget"
                                    >
                                        <x-icon name="phosphor-gear-six" class="w-4 h-4" />
                                    </button>

                                    {{-- Visibility Toggle --}}
                                    <button
                                        wire:click="toggleVisibility('{{ $widget['id'] }}')"
                                        class="btn btn-ghost btn-xs btn-square"
                                        title="{{ $isVisible ? 'Hide widget' : 'Show widget' }}" aria-label="{{ $isVisible ? 'Hide widget' : 'Show widget' }}"
                                    >
                                        <x-icon
                                            :name="$isVisible ? 'phosphor-eye' : 'phosphor-eye-slash'"
                                            class="w-4 h-4"
                                        />
                                    </button>

                                    {{-- Remove --}}
                                    <button
                                        wire:click="confirmRemoveWidget('{{ $widget['id'] }}')"
                                        class="btn btn-ghost btn-xs btn-square text-error hover:bg-error/10"
                                        title="Remove widget" aria-label="Remove widget"
                                    >
                                        <x-icon name="phosphor-trash" class="w-4 h-4" />
                                    </button>
                                </div>
                            </div>
                        </div>

                        {{-- Widget Content --}}
                        {{-- The edit controls float over the top of the widget rather than
                             pushing it down, so fixed-height tiles never clip their content. --}}
                        <div class="relative h-full overflow-y-auto">
                            {{-- Loading indicator overlay --}}
                            <div
                                x-show="updating"
                                x-transition:enter="transition ease-out duration-200"
                                x-transition:enter-start="opacity-0"
                                x-transition:enter-end="opacity-100"
                                x-transition:leave="transition ease-in duration-150"
                                x-transition:leave-start="opacity-100"
                                x-transition:leave-end="opacity-0"
                                class="absolute inset-0 bg-base-100/50 backdrop-blur-[2px] rounded-lg flex items-center justify-center z-10"
                                style="display: none;"
                            >
                                <span class="loading loading-spinner loading-md text-primary"></span>
                            </div>

                            {{-- Render Live Widget Component. Hidden widgets are only mounted
                                 while editing, so they don't query and poll in the background. --}}
                            @if($isShown || $editMode)
                            @switch($widget['type'])
                                @case('stat_card')
                                    <livewire:dashboard.widgets.stat-card
                                        :config="$widget['config']"
                                        :widget-id="$widget['id']"
                                        size="normal"
                                        wire:key="stat-{{ $componentKey }}"
                                    />
                                    @break

                                @case('chart')
                                    <livewire:dashboard.widgets.chart
                                        :config="$widget['config']"
                                        :widget-id="$widget['id']"
                                        size="normal"
                                        wire:key="chart-{{ $componentKey }}"
                                    />
                                    @break

                                @case('progress_bar')
                                    <livewire:dashboard.widgets.progress-bar
                                        :config="$widget['config']"
                                        :widget-id="$widget['id']"
                                        size="normal"
                                        wire:key="progress-{{ $componentKey }}"
                                    />
                                    @break

                                @case('list_widget')
                                    <livewire:dashboard.widgets.list-widget
                                        :config="$widget['config']"
                                        :widget-id="$widget['id']"
                                        size="normal"
                                        wire:key="list-{{ $componentKey }}"
                                    />
                                    @break

                                @case('timer')
                                    <livewire:dashboard.widgets.timer
                                        :config="$widget['config']"
                                        :widget-id="$widget['id']"
                                        size="normal"
                                        wire:key="timer-{{ $componentKey }}"
                                    />
                                    @break

                                @case('info_card')
                                    <livewire:dashboard.widgets.info-card
                                        :config="$widget['config']"
                                        :widget-id="$widget['id']"
                                        size="normal"
                                        wire:key="info-{{ $componentKey }}"
                                    />
                                    @break

                                @case('feed')
                                    <livewire:dashboard.widgets.feed
                                        :config="$widget['config']"
                                        :widget-id="$widget['id']"
                                        size="normal"
                                        wire:key="feed-{{ $componentKey }}"
                                    />
                                    @break

                                @case('sections_worked')
                                    <livewire:dashboard.widgets.sections-worked
                                        :config="$widget['config']"
                                        :widget-id="$widget['id']"
                                        size="normal"
                                        wire:key="sections-{{ $componentKey }}"
                                    />
                                    @break

                                @default
                                    <x-card class="h-full">
                                        <div class="flex flex-col items-center justify-center py-8 text-base-content/70">
                                            <x-icon name="phosphor-question" class="w-12 h-12 mb-3" />
                                            <p class="text-sm">Unknown widget type: {{ $widget['type'] }}</p>
                                        </div>
                                    </x-card>
                            @endswitch
                            @endif
                        </div>
                    </li>
                @endforeach

                {{-- Add Widget Card (edit mode only) --}}
                <li x-show="editMode" x-cloak class="row-span-2 list-none" style="order: 9999">
                    <button
                        wire:click="openWidgetPicker"
                        class="w-full h-full min-h-[120px] border-2 border-dashed border-base-300 rounded-lg p-6 text-center text-base-content/70 hover:border-primary hover:text-primary transition-colors pointer-coarse:min-w-11"
                    >
                        <x-icon name="phosphor-plus" class="w-8 h-8 mx-auto mb-2" />
                        <p class="text-sm font-medium">Add Widget</p>
                    </button>
                </li>
            </ul>
        </div>
    @else
        {{-- Empty State --}}
        <div class="text-center py-12">
            <x-icon name="phosphor-squares-four" class="w-16 h-16 mx-auto text-base-content/30 mb-4" />
            <p class="text-lg font-medium text-base-content mb-2">No widgets configured</p>
            <p class="text-sm text-base-content/60 mb-6">In edit mode, use "Add Widget" to build this dashboard.</p>
            @if(!$editMode)
                <x-button
                    label="Edit Layout"
                    icon="phosphor-note-pencil"
                    class="btn-primary"
                    wire:click="toggleEditMode"
                />
            @endif
        </div>
    @endif

    {{-- Delete Widget Confirmation Modal --}}
    <x-modal wire:model="showDeleteConfirmation" title="Remove Widget" class="backdrop-blur" persistent separator>
        <div class="space-y-4">
            <div class="flex items-start gap-3">
                <div class="p-3 bg-error/10 rounded-lg">
                    <x-icon name="phosphor-warning" class="w-6 h-6 text-error" />
                </div>
                <div>
                    <p class="font-medium mb-2">Remove this widget from the dashboard?</p>
                    <p class="text-sm text-base-content/70">The widget will be removed from your dashboard. You can add it back later.</p>
                </div>
            </div>
        </div>

        <x-slot:actions class="flex-wrap max-sm:w-full">
            <x-button
                label="Cancel"
                class="btn-ghost"
                wire:click="cancelRemoveWidget"
            />
            <x-button
                label="Remove Widget"
                class="btn-error"
                icon="phosphor-trash"
                wire:click="removeWidget"
                spinner="removeWidget"
            />
        </x-slot:actions>
    </x-modal>

    {{-- Widget Configurator (nested component) --}}
    <livewire:dashboard.widget-configurator wire:key="editor-configurator" />
</div>
