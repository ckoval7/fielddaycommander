// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Warns before leaving a page that has unsaved changes.
 *
 * Put `x-data="leaveGuard"` on an element whose `data-unsaved` attribute the
 * server renders as "true" while there is something to lose. Livewire morphs
 * the attribute after every request, so saving clears the warning.
 *
 * - wire:navigate links and back/forward between wire:navigate pages ask in
 *   the app's confirm dialog, and leave only once the person agrees.
 * - Everything else (plain links, reload, closing the tab) gets the
 *   browser's own "Leave site?" prompt through beforeunload.
 *
 * `data-leave-message` and `data-leave-label` set the dialog's wording.
 */
export default function leaveGuard() {
    // Kept outside Alpine's reactive data: history.pushState can't clone a proxy.
    const pageUrl = window.location.href;
    const pageState = history.state;

    return {
        leaving: false,

        init() {
            this.onNavigate = (event) => this.guardNavigation(event);
            this.onBeforeUnload = (event) => this.guardUnload(event);

            document.addEventListener('livewire:navigate', this.onNavigate);
            window.addEventListener('beforeunload', this.onBeforeUnload);
        },

        destroy() {
            document.removeEventListener('livewire:navigate', this.onNavigate);
            window.removeEventListener('beforeunload', this.onBeforeUnload);
        },

        hasUnsavedChanges() {
            return !this.leaving && this.$el.isConnected && this.$el.dataset.unsaved === 'true';
        },

        guardNavigation(event) {
            if (!this.hasUnsavedChanges()) {
                return;
            }

            event.preventDefault();

            const destination = event.detail.url;

            // Back or forward has already moved the address bar. Put this
            // page's address back while the person decides.
            if (event.detail.history) {
                history.pushState(pageState, '', pageUrl);
            }

            this.$confirm({
                message: this.$el.dataset.leaveMessage || "You have changes that aren't saved. Leave this page anyway?",
                confirmLabel: this.$el.dataset.leaveLabel || 'Leave page',
                danger: true,
            }).then((confirmed) => {
                if (confirmed) {
                    this.leaving = true;
                    window.Livewire.navigate(destination.href);
                }
            });
        },

        guardUnload(event) {
            if (!this.hasUnsavedChanges()) {
                return;
            }

            event.preventDefault();
            event.returnValue = '';
        },
    };
}
