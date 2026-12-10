// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Contact Queue - Alpine.js store-and-forward component for contact logging.
 *
 * Manages a localStorage-backed queue of contacts. Contacts are queued locally
 * and synced to the server via the /logging/contacts endpoint. Handles
 * offline detection, retry with exponential backoff, and sync status display.
 *
 * Usage in Blade:
 *   <div x-data="contactQueue(sessionId, csrfToken)">
 */
import { announce } from './announcer';
import { spokenAbbreviations } from '../spoken';

/** Where the Advanced Fields panel's open state is kept on this device. */
const ADVANCED_OPEN_KEY = 'fd-commander-advanced-open';

/** Prefix of the localStorage keys that hold each session's sub-mode on this device. */
const SUBMODE_KEY_PREFIX = 'fd-commander-submode-';

/** Where a half-typed contact waits while a band/mode switch loads the new session. */
const SWITCH_DRAFT_KEY = 'fd-commander-switch-draft';

/** RST (59, 599) or a digital-mode dB report (-10, +05). Matches AdvancedContactFields. */
const RST_PATTERN = /^([1-5][1-9][1-9]?|[+-]\d{1,2})$/;

/** When this device last confirmed its session's band and mode: {session_id, at} in local epoch ms. */
const BAND_MODE_CHECKED_KEY = 'fd-commander-band-mode-checked';

/** A 4- or 6-character Maidenhead locator. */
const GRID_PATTERN = /^[A-R]{2}\d{2}([A-X]{2})?$/i;

/** Words that switch mode when typed alone in the exchange box, by mode category. */
const MODE_COMMANDS = {
    CW: 'CW',
    PH: 'Phone',
    PHONE: 'Phone',
    SSB: 'Phone',
    VOICE: 'Phone',
    DIG: 'Digital',
    DIGI: 'Digital',
    DIGITAL: 'Digital',
    DATA: 'Digital',
};

function emptyAdvancedFields(frequency = '') {
    return { frequency, rst_sent: '', rst_received: '', grid_square: '', contact_name: '', notes: '' };
}

function readStorage(storage, key) {
    try {
        return storage.getItem(key);
    } catch {
        return null;
    }
}

function writeStorage(storage, key, value) {
    try {
        if (value === null) {
            storage.removeItem(key);
        } else {
            storage.setItem(key, value);
        }
    } catch {
        // Private windows and blocked storage: the feature still works for this page.
    }
}

/** Prefix of the localStorage keys that hold each session's queue. */
const QUEUE_KEY_PREFIX = 'fd-commander-queue-';

/**
 * Session ids of the unsynced contacts in the stored queue under this key.
 * An unreadable queue can't be vouched for, so it keeps its own session.
 */
function unsyncedSessionIds(storage, key) {
    let entries;
    try {
        entries = JSON.parse(storage.getItem(key) ?? '[]');
    } catch {
        const id = Number.parseInt(key.slice(QUEUE_KEY_PREFIX.length), 10);
        return Number.isInteger(id) ? [id] : [];
    }
    return (Array.isArray(entries) ? entries : [])
        .filter(c => c?.status !== 'synced' && Number.isInteger(c?.operating_session_id))
        .map(c => c.operating_session_id);
}

/**
 * Ids of every session this browser still holds unsynced contacts for,
 * across all stored queues (a band/mode switch carries contacts into the
 * next session's queue). Null when localStorage can't be read.
 */
export function queuedSessionIds(storage = localStorage) {
    try {
        const ids = new Set();
        for (let i = 0; i < storage.length; i++) {
            const key = storage.key(i);
            if (!key?.startsWith(QUEUE_KEY_PREFIX)) {
                continue;
            }
            for (const id of unsyncedSessionIds(storage, key)) {
                ids.add(id);
            }
        }
        return [...ids];
    } catch {
        return null;
    }
}

/**
 * Add the queue report to a sign-out form so the server keeps sessions that
 * still have contacts waiting here and removes the empty rest. Leaves the
 * form alone when storage can't be read, and the server then keeps them all.
 */
export function stampQueuedSessions(form) {
    const ids = queuedSessionIds();
    if (ids === null || !form) {
        return;
    }
    const set = (name, value) => {
        let input = form.querySelector(`input[name="${name}"]`);
        if (!input) {
            input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            form.appendChild(input);
        }
        input.value = value;
    };
    set('queue_checked', '1');
    set('queued_sessions', ids.join(','));
}

export default function contactQueue(sessionId, csrfToken, sessionContext) {
    return {
        queue: [],
        isOnline: navigator.onLine,
        syncIntervalId: null,
        storageKey: `${QUEUE_KEY_PREFIX}${sessionId}`,
        // True while the last attempt to save the queue to localStorage failed.
        storageFailing: false,
        recallIndex: -1,
        recalledContactId: null,
        recalledUuid: null,
        recalledExchange: '',
        pendingIndicatorDelayMs: 1000,
        syncedFallbackMs: 10000,
        now: Date.now(),
        unhookMorphed: null,
        // Server clock minus this device's clock, in ms. QSO times are stamped
        // on the server's clock (which follows Developer Tools' fake clock),
        // so a device whose clock is wrong still logs the right time.
        clockOffsetMs: Number.isFinite(sessionContext?.server_time_ms)
            ? sessionContext.server_time_ms - Date.now()
            : 0,
        // Advanced Fields. Frequency stays set between contacts; the rest
        // clear once a contact is queued.
        advanced: emptyAdvancedFields(),
        advancedOpen: readStorage(localStorage, ADVANCED_OPEN_KEY) === '1',
        // Optional sub-mode (FT8, SSTV). Stays set between contacts and is
        // kept per session on this device, so leaving and coming back
        // doesn't clear it.
        submode: readStorage(localStorage, `${SUBMODE_KEY_PREFIX}${sessionId}`) ?? '',
        // The fields as they were before a recall loaded a contact's own.
        advancedBeforeRecall: null,
        // {band_id, name} when a dial frequency is on another band.
        offBandSuggestion: null,
        switching: false,
        switchError: '',
        bandModeCheckedFallback: null,
        // Minutes since the band and mode were last confirmed, while the
        // "still on this band?" prompt is open.
        bandModeIdleMinutes: 0,
        // The exchange box whose contact waits for the operator to answer
        // the prompt, when it opened at log time.
        bandModeHeldInput: null,
        onVisibilityChange: null,

        init() {
            this.loadQueue();
            this.restoreSwitchDraft();

            this.$watch('submode', (value) => {
                writeStorage(localStorage, `${SUBMODE_KEY_PREFIX}${sessionId}`, value.trim() === '' ? null : value);
            });
            this.seedBandModeChecked();
            this.$nextTick(() => this.checkBandModeIfStale());

            // Coming back to the tab (or unlocking the phone) after a while
            // asks again, since the radio may have moved meanwhile.
            this.onVisibilityChange = () => {
                if (document.visibilityState === 'visible') {
                    this.checkBandModeIfStale();
                }
            };
            document.addEventListener('visibilitychange', this.onVisibilityChange);

            globalThis.addEventListener('online', () => {
                this.isOnline = true;
                void this.syncNext();
            });
            globalThis.addEventListener('offline', () => {
                this.isOnline = false;
            });

            this.syncIntervalId = setInterval(() => this.syncNext(), 3000);

            // Screen readers hear what sighted operators see change.
            this.$watch('parseError', (message) => {
                if (message) {
                    announce(spokenAbbreviations(message), { assertive: true });
                }
            });
            this.$watch('isOnline', (online) => {
                announce(online
                    ? 'Online. Syncing contacts'
                    : 'Offline. Saving contacts on this device', { assertive: !online });
            });
            this.$watch('recalledExchange', (exchange) => {
                if (exchange) {
                    announce(`${exchange}, editing. Enter saves, Delete deletes, Escape cancels`);
                }
            });

            // Drop queued copies once the server-rendered row for the same
            // contact lands, so the log never shows both or neither.
            this.unhookMorphed = globalThis.Livewire?.hook('morphed', () => this.pruneConfirmed()) ?? null;
        },

        destroy() {
            if (this.syncIntervalId) {
                clearInterval(this.syncIntervalId);
            }
            this.unhookMorphed?.();
            document.removeEventListener('visibilitychange', this.onVisibilityChange);
        },

        /**
         * Start tracking this session's last band/mode confirmation on this
         * device. The server's figure (session start or latest contact) seeds
         * it the first time; after that this device's own record wins, since
         * a page restored from history carries a stale server figure.
         */
        seedBandModeChecked() {
            if (this.bandModeCheckedAt() !== null) {
                return;
            }
            const idleMs = Number(sessionContext?.band_mode_idle_ms);
            this.markBandModeChecked(Date.now() - (Number.isFinite(idleMs) ? idleMs : 0));
        },

        /**
         * When this device last confirmed this session's band and mode, in
         * local epoch ms, or null when it has no record for this session.
         */
        bandModeCheckedAt() {
            try {
                const stored = JSON.parse(readStorage(localStorage, BAND_MODE_CHECKED_KEY) ?? 'null');
                return stored?.session_id === sessionId && Number.isFinite(stored.at) ? stored.at : null;
            } catch {
                return null;
            }
        },

        markBandModeChecked(at = Date.now()) {
            this.bandModeCheckedFallback = at;
            writeStorage(localStorage, BAND_MODE_CHECKED_KEY, JSON.stringify({ session_id: sessionId, at }));
        },

        /**
         * Ask the operator to check the radio is still on this band and mode
         * when nothing has been logged here for a while.
         */
        checkBandModeIfStale() {
            const dialog = this.$refs.bandModeCheck;
            const limitMs = Number(sessionContext?.band_mode_check_after_ms);
            if (!dialog || dialog.open || this.switching || !Number.isFinite(limitMs) || limitMs <= 0) {
                return false;
            }
            // Storage can be unavailable; fall back to what this page saw.
            const checkedAt = this.bandModeCheckedAt() ?? this.bandModeCheckedFallback ?? Date.now();
            const idleMs = Date.now() - checkedAt;
            if (idleMs < limitMs) {
                return false;
            }
            this.bandModeIdleMinutes = Math.floor(idleMs / 60000);
            dialog.showModal();
            this.$nextTick(() => this.$refs.bandModeConfirm?.focus());
            return true;
        },

        /**
         * The operator says the radio is still on this band and mode. A
         * contact held when the prompt opened is logged now.
         */
        confirmBandMode() {
            const held = this.bandModeHeldInput;
            this.dismissBandModeCheck();
            if (held) {
                this.logContact(held);
            }
        },

        /**
         * Close the prompt (Escape) without logging a held contact, which
         * stays in the box for the operator to check and log.
         */
        dismissBandModeCheck() {
            this.bandModeHeldInput = null;
            this.markBandModeChecked();
            this.$refs.bandModeCheck?.close();
            document.getElementById('exchange-input')?.focus();
        },

        /**
         * The operator wants another band or mode: close the prompt and put
         * them on the band picker that's showing.
         */
        changeBandMode() {
            this.bandModeHeldInput = null;
            this.markBandModeChecked();
            this.$refs.bandModeCheck?.close();
            const picker = [...document.querySelectorAll('[data-band-switch]')].find(el => el.offsetParent !== null);
            picker?.focus();
        },

        /**
         * Remove queue entries whose contact the server has already rendered.
         * Failed and in-edit entries stay so the operator can act on them.
         */
        pruneConfirmed() {
            const rendered = new Set(
                [...document.querySelectorAll('[data-contact-uuid]')].map(el => el.dataset.contactUuid)
            );
            const remaining = this.queue.filter(c =>
                !rendered.has(c.uuid) || c.status === 'failed' || c.status === 'editing'
            );
            if (remaining.length !== this.queue.length) {
                this.queue = remaining;
                this.saveQueue();
            }
        },

        get pendingContacts() {
            return this.queue.filter(c => c.status === 'pending' || c.status === 'syncing' || c.status === 'editing');
        },

        get failedContacts() {
            return this.queue.filter(c => c.status === 'failed');
        },

        get pendingCount() {
            return this.pendingContacts.length;
        },

        /**
         * Contacts that have been waiting long enough to surface a pending
         * indicator. Hides the momentary flash on a fast connection.
         */
        get visiblePendingCount() {
            return this.pendingContacts.filter(c => this.isPendingIndicatorVisible(c)).length;
        },

        isPendingIndicatorVisible(contact) {
            if (contact.status !== 'pending' && contact.status !== 'syncing') {
                return false;
            }
            return this.now - (contact.queued_at || 0) >= this.pendingIndicatorDelayMs;
        },

        /**
         * Re-check pending indicators once the delay elapses for a freshly queued contact.
         */
        schedulePendingIndicator(entry) {
            entry.queued_at = Date.now();
            this.now = entry.queued_at;
            setTimeout(() => {
                this.now = Date.now();
            }, this.pendingIndicatorDelayMs);
        },

        /**
         * Warn while the queue can't be saved on this device and contacts are
         * still waiting, so a reload or closed tab would lose them.
         */
        get storageWarningVisible() {
            return this.storageFailing
                && this.queue.some(c => c.status !== 'synced');
        },

        /**
         * Queued contacts that belong to this session. Contacts carried over
         * from a band/mode switch count toward the session they were made in.
         */
        get sessionQueueCount() {
            return this.queue.filter(c => c.operating_session_id === sessionId).length;
        },

        /**
         * True while a contact made in this session hasn't synced yet. Ending
         * or switching away then keeps the session even if the server has no
         * contacts for it, so the queued ones still have somewhere to land.
         */
        get hasUnsyncedSessionContacts() {
            return this.queue.some(c => c.operating_session_id === sessionId && c.status !== 'synced');
        },

        get failedCount() {
            return this.failedContacts.length;
        },

        get syncStatus() {
            if (!this.isOnline) {
                return 'offline';
            }
            if (this.failedCount > 0) {
                return 'failed';
            }
            if (this.visiblePendingCount > 0) {
                return 'syncing';
            }
            return 'synced';
        },

        get statusLabel() {
            switch (this.syncStatus) {
                case 'offline':
                    return `Offline · ${this.pendingCount + this.failedCount} queued`;
                case 'failed':
                    return `${this.failedCount} failed`;
                case 'syncing':
                    return `${this.pendingCount} pending`;
                default:
                    return '';
            }
        },

        get statusDotClass() {
            switch (this.syncStatus) {
                case 'offline':
                    return 'bg-error';
                case 'failed':
                    return 'bg-error';
                case 'syncing':
                    return 'bg-warning';
                default:
                    return 'bg-success';
            }
        },

        enqueue(contactData) {
            const entry = {
                uuid: crypto.randomUUID?.() ?? ([1e7]+-1e3+-4e3+-8e3+-1e11).toString().replaceAll(/[018]/g, c => (c ^ crypto.getRandomValues(new Uint8Array(1))[0] & 15 >> c / 4).toString(16)),
                operating_session_id: sessionId,
                band_id: contactData.band_id,
                mode_id: contactData.mode_id,
                submode: contactData.submode || null,
                callsign: contactData.callsign,
                section_id: contactData.section_id,
                section_code: contactData.section_code || '',
                exchange_class: contactData.exchange_class,
                power_watts: contactData.power_watts,
                is_gota_contact: contactData.is_gota_contact || false,
                gota_operator_first_name: contactData.gota_operator_first_name || null,
                gota_operator_last_name: contactData.gota_operator_last_name || null,
                gota_operator_callsign: contactData.gota_operator_callsign || null,
                gota_operator_user_id: contactData.gota_operator_user_id || null,
                ...this.emptyToNull(contactData.advanced ?? {}),
                qso_time: new Date(this.serverNow()).toISOString(),
                clock_offset_ms: this.clockOffsetMs,
                status: 'pending',
                attempts: 0,
                last_error: null,
            };

            this.schedulePendingIndicator(entry);
            this.markBandModeChecked();
            this.queue.unshift(entry);
            this.saveQueue();
            void this.syncNext();

            return entry;
        },

        /**
         * Parse exchange client-side and queue to localStorage immediately.
         * No server round-trip — sync happens in the background.
         */
        logContact(inputEl) {
            const rawInput = (inputEl?.value || '').trim();
            if (!rawInput) {
                this.parseError = 'Enter callsign, class, and section';
                return;
            }

            const command = this.parseSwitchCommand(rawInput);
            if (command) {
                void this.switchBandMode(command.band_id, command.mode_id, { keepDraft: false });
                return;
            }

            const restriction = this.restrictedBandCommand(rawInput);
            if (restriction) {
                this.parseError = restriction;
                return;
            }

            if (sessionContext.is_gota && !this.hasGotaOperator()) {
                this.parseError = 'Enter the GOTA operator in the GOTA Operator panel before logging.';
                return;
            }

            const parsed = this.parseExchange(rawInput);
            if (!parsed) return; // parseError already set

            const advanced = this.parseAdvancedFields();
            if (!advanced) return; // parseError already set

            // A screen left open for a while asks before the contact goes in
            // on what may be the wrong band or mode.
            if (this.checkBandModeIfStale()) {
                this.bandModeHeldInput = inputEl;
                return;
            }

            const dupeHint = this.liveDupeHint(rawInput);

            const entry = this.enqueue({
                band_id: sessionContext.band_id,
                mode_id: sessionContext.mode_id,
                submode: this.submode.trim() || null,
                callsign: parsed.callsign,
                section_id: parsed.section_id,
                section_code: parsed.section_code,
                exchange_class: (parsed.transmitter_count + parsed.class_code).toUpperCase(),
                power_watts: sessionContext.power_watts,
                is_gota_contact: sessionContext.is_gota || false,
                gota_operator_first_name: sessionContext.gota_operator_first_name || null,
                gota_operator_last_name: sessionContext.gota_operator_last_name || null,
                gota_operator_callsign: sessionContext.gota_operator_callsign || null,
                gota_operator_user_id: sessionContext.gota_operator_user_id || null,
                advanced,
            });

            this.announceLogged(entry, dupeHint);

            // Clear input and refocus
            inputEl.value = '';
            this.parseError = '';
            this.advanced = emptyAdvancedFields(this.advanced.frequency);
            // Sync Livewire state so wire:model.live stays in sync
            const wire = globalThis.Livewire?.find(inputEl.closest(String.raw`[wire\:id]`)?.getAttribute('wire:id'));
            if (wire) {
                try {
                    wire.set('exchangeInput', '');
                } catch (e) {
                    // Silently ignored - Livewire state sync is best-effort; input is already cleared in the DOM
                    console.warn('Failed to sync Livewire exchangeInput state:', e);
                }
            }
            inputEl.focus();
        },

        parseError: '',

        /**
         * How long to wait for the server's answer before confirming a logged
         * contact without it.
         */
        announceFallbackMs: 3000,

        /** Confirmations waiting on the server's dupe verdict, keyed by uuid. */
        pendingAnnouncements: {},

        /**
         * Whether the live dupe check already flagged exactly this exchange.
         * It lags fast typing, so it is only a fallback for the server's answer.
         */
        liveDupeHint(rawInput) {
            const wire = this.$wire;
            return Boolean(wire?.isDuplicate)
                && String(wire?.exchangeInput ?? '').trim().toUpperCase() === rawInput.toUpperCase();
        },

        /**
         * Confirm a logged contact to screen readers. Online, wait for the sync
         * response so the dupe flag is the one the contact was stored with;
         * offline, or if the server is slow, fall back to the live dupe check.
         */
        announceLogged(entry, dupeHint) {
            if (!this.isOnline) {
                this.speakLogged(entry.callsign, dupeHint, true);
                return;
            }

            this.pendingAnnouncements[entry.uuid] = {
                callsign: entry.callsign,
                dupeHint,
                timer: setTimeout(() => this.settleAnnouncement(entry.uuid), this.announceFallbackMs),
            };
        },

        /**
         * Speak a waiting confirmation once, with the server's dupe verdict
         * when there is one and the live check's otherwise.
         */
        settleAnnouncement(uuid, isDupe = null, savedLocally = false) {
            const pending = this.takeAnnouncement(uuid);
            if (pending) {
                this.speakLogged(pending.callsign, isDupe ?? pending.dupeHint, savedLocally);
            }
        },

        /** Drop a waiting confirmation, e.g. when a sync failure is announced instead. */
        takeAnnouncement(uuid) {
            const pending = this.pendingAnnouncements[uuid];
            if (pending) {
                clearTimeout(pending.timer);
                delete this.pendingAnnouncements[uuid];
            }
            return pending ?? null;
        },

        speakLogged(callsign, isDupe, savedLocally) {
            const parts = [`${callsign} logged`];

            if (isDupe) {
                parts.push('dupe');
            }
            if (savedLocally) {
                parts.push('saved on this device');
            }

            announce(parts.join(', '));
        },

        /**
         * GOTA contacts are credited to the GOTA operator: a linked user, or a first and last name.
         */
        hasGotaOperator() {
            const firstName = (sessionContext.gota_operator_first_name || '').trim();
            const lastName = (sessionContext.gota_operator_last_name || '').trim();
            return Boolean(sessionContext.gota_operator_user_id) || (firstName !== '' && lastName !== '');
        },

        /**
         * Client-side exchange parser.
         * Format: CALLSIGN CLASS SECTION (e.g. "W1AW 3A CT")
         */
        parseExchange(input) {
            const tokens = input.toUpperCase().replaceAll('Ø', '0').trim().split(/\s+/);

            if (tokens.length < 3) {
                this.parseError = `Enter callsign, class, and section (e.g. ${sessionContext.exchange_example || 'W1AW 3A CT'})`;
                return null;
            }
            if (tokens.length > 3) {
                this.parseError = 'Use only callsign, class, and section';
                return null;
            }

            const callsign = tokens[0];
            if (callsign.length < 3 || callsign.length > 20 ||
                !/\d/.test(callsign) || !/[A-Z]/.test(callsign) ||
                !/^[A-Z0-9/]+$/.test(callsign)) {
                this.parseError = `Invalid callsign: ${callsign}`;
                return null;
            }

            if (!/^\d{1,2}[A-FHIMO]$/i.test(tokens[1])) {
                this.parseError = `Invalid class: ${tokens[1]} (use a number and class letter, e.g. 3A or 2M)`;
                return null;
            }

            // Only the class letters this event's rulebook defines are legal,
            // so a Field Day log rejects Winter Field Day classes and vice
            // versa. Falls through when the server sent no list.
            const validClasses = sessionContext.class_codes;
            const letter = tokens[1].slice(-1).toUpperCase();
            if (Array.isArray(validClasses) && validClasses.length > 0 && !validClasses.includes(letter)) {
                this.parseError = `Class ${letter} is not valid for this event`;
                return null;
            }

            const sectionCode = tokens[2];
            const sectionId = sessionContext.sections?.[sectionCode];
            if (!sectionId) {
                this.parseError = `Unknown section: ${sectionCode}`;
                return null;
            }

            const classMatch = tokens[1].match(/^(\d{1,2})([A-FHIMO])$/i);
            const transmitter_count = classMatch[1];
            const class_code = classMatch[2].toUpperCase();

            this.parseError = '';
            return { callsign, section_id: sectionId, section_code: sectionCode, transmitter_count, class_code };
        },

        /**
         * Check and convert the Advanced Fields for queuing, or return null
         * with parseError set. A frequency on another band offers a switch.
         */
        parseAdvancedFields() {
            this.offBandSuggestion = null;
            const fields = this.advanced;
            const result = {};

            const frequency = String(fields.frequency ?? '').trim();
            if (frequency !== '') {
                const frequencyHz = this.parseFrequency(frequency);
                if (frequencyHz === null) {
                    return null;
                }
                result.frequency_hz = frequencyHz;
            }

            for (const [field, label] of [['rst_sent', 'sent'], ['rst_received', 'received']]) {
                const value = String(fields[field] ?? '').trim().toUpperCase();
                if (value !== '' && !RST_PATTERN.test(value)) {
                    this.parseError = `Invalid ${label} report: ${value} (e.g. 59, 599, or -10)`;
                    return null;
                }
                result[field] = value;
            }

            const grid = String(fields.grid_square ?? '').trim();
            if (grid !== '' && !GRID_PATTERN.test(grid)) {
                this.parseError = `Invalid grid square: ${grid} (e.g. FN31 or FN31pr)`;
                return null;
            }
            result.grid_square = grid === '' ? '' : grid.slice(0, 4).toUpperCase() + grid.slice(4).toLowerCase();
            result.contact_name = String(fields.contact_name ?? '').trim().slice(0, 50);
            result.notes = String(fields.notes ?? '').trim().slice(0, 500);

            return result;
        },

        /**
         * Convert a frequency in MHz to Hz, or return null with parseError
         * set. A frequency on another band offers a switch.
         */
        parseFrequency(frequency) {
            const mhz = Number(frequency.replace(',', '.'));
            if (!Number.isFinite(mhz) || mhz <= 0) {
                this.parseError = `Invalid frequency: ${frequency} (enter MHz, e.g. 14.074)`;
                return null;
            }
            const bandId = this.bandIdForMhz(mhz);
            const range = sessionContext.band_ranges?.[sessionContext.band_id];
            if (range && bandId !== sessionContext.band_id) {
                if (bandId) {
                    this.offBandSuggestion = { band_id: bandId, name: sessionContext.band_ranges[bandId].name };
                    this.parseError = `${frequency} MHz is on ${this.offBandSuggestion.name}, not ${range.name}.`;
                } else {
                    this.parseError = `${frequency} MHz is not on ${range.name}.`;
                }
                return null;
            }
            return Math.round(mhz * 1_000_000);
        },

        /**
         * The band a frequency in MHz falls on, or null.
         */
        bandIdForMhz(mhz) {
            for (const [id, range] of Object.entries(sessionContext.band_ranges ?? {})) {
                if (mhz >= range.low && mhz <= range.high) {
                    return Number(id);
                }
            }
            return null;
        },

        /**
         * Blank strings as null, so the server stores nothing rather than ''.
         */
        emptyToNull(fields) {
            return Object.fromEntries(Object.entries(fields).map(([key, value]) => [key, value === '' ? null : value]));
        },

        get frequencyPlaceholder() {
            return String(sessionContext.band_ranges?.[sessionContext.band_id]?.low ?? '');
        },

        get reportPlaceholder() {
            return { CW: '599', Phone: '59', Digital: '-10' }[sessionContext.mode_category] ?? '59';
        },

        /** Digital reports need a minus sign, which phone number pads don't have. */
        get reportInputMode() {
            return sessionContext.mode_category === 'Digital' ? 'text' : 'numeric';
        },

        /**
         * Clear what was typed for this contact. The frequency stays.
         */
        clearAdvanced() {
            this.advanced = emptyAdvancedFields(this.advanced.frequency);
            this.offBandSuggestion = null;
            this.parseError = '';
        },

        toggleAdvanced(focusFirst = false) {
            this.advancedOpen = !this.advancedOpen;
            writeStorage(localStorage, ADVANCED_OPEN_KEY, this.advancedOpen ? '1' : '0');
            if (this.advancedOpen && focusFirst) {
                // After x-show has displayed the panel; a hidden field can't take focus.
                this.$nextTick(() => requestAnimationFrame(() => document.getElementById('log-frequency')?.focus()));
            } else if (!this.advancedOpen) {
                document.getElementById('exchange-input')?.focus();
            }
        },

        /**
         * A band and/or mode typed alone in the exchange box ("40M", "40",
         * "CW", "20M CW"), as the session it switches to, or null when the
         * input is anything else.
         */
        parseSwitchCommand(input) {
            const tokens = input.toUpperCase().trim().split(/\s+/);
            if (tokens.length === 0 || tokens.length > 2) {
                return null;
            }

            let bandId = null;
            let modeId = null;
            for (const token of tokens) {
                const band = (sessionContext.bands ?? []).find(b =>
                    b.name.toUpperCase() === token || b.name.toUpperCase() === `${token}M`
                );
                const category = MODE_COMMANDS[token];
                const mode = category ? (sessionContext.modes ?? []).find(m => m.category === category) : null;

                if (band && bandId === null) {
                    bandId = band.id;
                } else if (mode && modeId === null) {
                    modeId = mode.id;
                } else {
                    return null;
                }
            }

            return {
                band_id: bandId ?? sessionContext.band_id,
                mode_id: modeId ?? sessionContext.mode_id,
            };
        },

        /**
         * Why a band typed alone ("20M", "20M CW") can't be used at this
         * station, or null when the input isn't such a band.
         */
        restrictedBandCommand(input) {
            const tokens = input.toUpperCase().trim().split(/\s+/);
            if (tokens.length === 0 || tokens.length > 2) {
                return null;
            }

            let restricted = null;
            for (const token of tokens) {
                const band = (sessionContext.restricted_bands ?? []).find(b =>
                    b.name.toUpperCase() === token || b.name.toUpperCase() === `${token}M`
                );

                if (band && restricted === null) {
                    restricted = band;
                } else if (!MODE_COMMANDS[token]) {
                    return null;
                }
            }

            return restricted?.message ?? null;
        },

        /**
         * End this session and continue on another band and mode. Contacts
         * still waiting to sync move to the new session's queue (they keep
         * their own session, band and mode), the frequency comes along when
         * it's on the new band, and with keepDraft so does the half-typed
         * contact. With logOnArrival that contact is logged on the new
         * session as soon as it loads (the off-band frequency offer).
         */
        async switchBandMode(bandId, modeId, { keepDraft = true, logOnArrival = false } = {}) {
            bandId = Number(bandId);
            modeId = Number(modeId);
            this.switchError = '';

            if (this.switching || (bandId === sessionContext.band_id && modeId === sessionContext.mode_id)) {
                return;
            }
            if (!navigator.onLine) {
                this.switchError = 'You are offline. Reconnect to change band or mode.';
                return;
            }

            this.switching = true;
            let result;
            try {
                result = await this.$wire.switchBandMode(bandId, modeId, !this.hasUnsyncedSessionContacts);
            } catch (e) {
                console.warn('Band/mode switch failed:', e);
                result = null;
            }

            if (!result?.ok) {
                this.switching = false;
                this.switchError = result?.message ?? 'Band and mode could not be changed. Try again.';
                return;
            }

            this.carryQueueTo(result.session_id);

            // The sub-mode carries over while the mode stays in the same
            // category (FT8 still fits after a band change, not on phone).
            const newCategory = sessionContext.modes?.find(m => m.id === modeId)?.category;
            if (this.submode.trim() !== '' && newCategory === sessionContext.mode_category) {
                writeStorage(localStorage, `${SUBMODE_KEY_PREFIX}${result.session_id}`, this.submode);
            }

            // The frequency rides along when it's on the new band. With
            // keepDraft, so does the contact being typed.
            const input = document.getElementById('exchange-input');
            const range = sessionContext.band_ranges?.[bandId];
            const mhz = Number(String(this.advanced.frequency ?? '').replace(',', '.'));
            const keepFrequency = range && Number.isFinite(mhz) && mhz >= range.low && mhz <= range.high;
            writeStorage(sessionStorage, SWITCH_DRAFT_KEY, JSON.stringify({
                session_id: result.session_id,
                exchange: keepDraft ? (input?.value ?? '') : '',
                log_on_arrival: keepDraft && logOnArrival,
                advanced: {
                    ...(keepDraft ? this.advanced : emptyAdvancedFields()),
                    frequency: keepFrequency ? this.advanced.frequency : '',
                },
            }));

            if (globalThis.Livewire?.navigate) {
                globalThis.Livewire.navigate(result.url);
            } else {
                globalThis.location.assign(result.url);
            }
        },

        /**
         * Move every unsynced contact into another session's stored queue.
         */
        carryQueueTo(newSessionId) {
            const waiting = this.queue.filter(c => c.status !== 'synced');
            if (waiting.length === 0) {
                return;
            }
            const key = `${QUEUE_KEY_PREFIX}${newSessionId}`;
            let existing = [];
            try {
                existing = JSON.parse(readStorage(localStorage, key) ?? '[]');
            } catch {
                existing = [];
            }
            const known = new Set(existing.map(c => c.uuid));
            writeStorage(localStorage, key, JSON.stringify([...waiting.filter(c => !known.has(c.uuid)), ...existing]));
            this.queue = [];
            writeStorage(localStorage, this.storageKey, null);
        },

        /**
         * Refill the composer with what was being typed when the band or
         * mode was switched.
         */
        restoreSwitchDraft() {
            const raw = readStorage(sessionStorage, SWITCH_DRAFT_KEY);
            if (!raw) {
                return;
            }
            writeStorage(sessionStorage, SWITCH_DRAFT_KEY, null);
            try {
                const draft = JSON.parse(raw);
                if (draft.session_id !== sessionId) {
                    return;
                }
                this.advanced = { ...emptyAdvancedFields(), ...draft.advanced };
                if (draft.exchange) {
                    this.$nextTick(() => {
                        const input = document.getElementById('exchange-input');
                        if (!input) {
                            return;
                        }
                        input.value = draft.exchange;
                        input.focus();
                        if (draft.log_on_arrival) {
                            // Anything that doesn't pass stays in the box with its error.
                            this.logContact(input);
                        } else {
                            input.dispatchEvent(new Event('input', { bubbles: true }));
                        }
                    });
                }
            } catch {
                // A malformed draft is dropped; the operator retypes.
            }
        },

        /**
         * Current time on the server's clock, in epoch ms.
         */
        serverNow() {
            return Date.now() + this.clockOffsetMs;
        },

        /**
         * Update the clock offset from a sync response's X-Server-Time header,
         * allowing half the round trip for the response to arrive.
         */
        measureClockOffset(response, sentAt) {
            const serverTime = Number(response.headers?.get?.('X-Server-Time'));
            if (!Number.isFinite(serverTime) || serverTime <= 0) {
                return;
            }
            const receivedAt = Date.now();
            this.clockOffsetMs = Math.round(serverTime + (receivedAt - sentAt) / 2 - receivedAt);
        },

        /**
         * Shift a queued contact's time by how much the clock offset has
         * changed since it was stamped, so a contact stamped with a wrong (or
         * no) offset is re-dated on the server's clock.
         */
        restamp(entry) {
            const delta = this.clockOffsetMs - (entry.clock_offset_ms ?? 0);
            entry.qso_time = new Date(Date.parse(entry.qso_time) + delta).toISOString();
            entry.clock_offset_ms = this.clockOffsetMs;
        },

        isFutureTimeError(entry) {
            return entry.last_error_code === 'qso_time_in_future'
                || (entry.last_error ?? '').includes('dated in the future');
        },

        /**
         * The server turned a queued contact down (422): re-date it once if it
         * was stamped in the future, otherwise mark it failed.
         */
        handleRejectedSync(candidate, errorData) {
            if (errorData.code === 'qso_time_in_future' && !candidate.restamped) {
                // Stamped with a wrong clock offset (or before offsets
                // were measured): re-date it on the server clock once
                // and send it again.
                if (Number.isFinite(errorData.server_time)) {
                    this.clockOffsetMs = errorData.server_time - Date.now();
                }
                this.restamp(candidate);
                candidate.restamped = true;
                candidate.status = 'pending';
                this.saveQueue();
                return;
            }
            candidate.status = 'failed';
            candidate.attempts++;
            candidate.lastAttemptTime = Date.now();
            candidate.last_error = errorData.message || 'Contact could not be synced. Check its details.';
            candidate.last_error_code = errorData.code ?? null;
            this.saveQueue();
            this.takeAnnouncement(candidate.uuid);
            // Retries fail the same way; say it once.
            if (candidate.attempts === 1) {
                this.announceSyncFailure(candidate);
            }
        },

        announceSyncFailure(candidate) {
            announce(`${candidate.callsign} sync failed. ${candidate.last_error}`, { assertive: true });
        },

        async syncNext() {
            if (!this.isOnline) {
                return;
            }

            const candidate = this.queue.find(c => {
                if (c.status === 'pending') {
                    return true;
                }
                if (c.status === 'failed' && c.attempts < 10) {
                    const backoff = Math.min(3000 * Math.pow(2, c.attempts), 60000);
                    const elapsed = Date.now() - (c.lastAttemptTime || 0);
                    return elapsed >= backoff;
                }
                return false;
            });

            if (!candidate) {
                return;
            }

            candidate.status = 'syncing';
            this.saveQueue();

            const sentAt = Date.now();

            try {
                const response = await fetch('/logging/contacts', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || csrfToken,
                    },
                    body: JSON.stringify({
                        uuid: candidate.uuid,
                        operating_session_id: candidate.operating_session_id,
                        band_id: candidate.band_id,
                        mode_id: candidate.mode_id,
                        submode: candidate.submode || null,
                        callsign: candidate.callsign,
                        section_id: candidate.section_id,
                        exchange_class: candidate.exchange_class,
                        power_watts: candidate.power_watts,
                        qso_time: candidate.qso_time,
                        is_gota_contact: candidate.is_gota_contact || false,
                        gota_operator_first_name: candidate.gota_operator_first_name || null,
                        gota_operator_last_name: candidate.gota_operator_last_name || null,
                        gota_operator_callsign: candidate.gota_operator_callsign || null,
                        gota_operator_user_id: candidate.gota_operator_user_id || null,
                        frequency_hz: candidate.frequency_hz ?? null,
                        rst_sent: candidate.rst_sent ?? null,
                        rst_received: candidate.rst_received ?? null,
                        grid_square: candidate.grid_square ?? null,
                        contact_name: candidate.contact_name ?? null,
                        notes: candidate.notes ?? null,
                    }),
                });

                this.measureClockOffset(response, sentAt);

                if (response.ok) {
                    const result = await response.json();
                    this.settleAnnouncement(candidate.uuid, Boolean(result?.is_duplicate));

                    // Keep the entry on screen as 'synced' until the refreshed
                    // server row replaces it (see pruneConfirmed), so the log
                    // doesn't drop a line and then re-add it.
                    const synced = this.queue.find(c => c.uuid === candidate.uuid);
                    if (synced) {
                        synced.status = 'synced';
                        this.saveQueue();
                        setTimeout(() => {
                            this.queue = this.queue.filter(c => !(c.uuid === candidate.uuid && c.status === 'synced'));
                            this.saveQueue();
                        }, this.syncedFallbackMs);
                    }

                    // Notify the Livewire component to refresh the recent
                    // contacts list. Uses Livewire's event dispatch which is
                    // reliable after wire:navigate SPA transitions.
                    globalThis.Livewire?.dispatch('contact-synced');
                } else if (response.status === 422) {
                    this.handleRejectedSync(candidate, await response.json());
                } else if (response.status === 401 || response.status === 419) {
                    // Session or CSRF expired - stop retrying, user must refresh
                    candidate.status = 'failed';
                    candidate.attempts = 999;
                    candidate.last_error = 'Session expired. Please refresh the page, then retry.';
                    this.saveQueue();
                    this.takeAnnouncement(candidate.uuid);
                    this.announceSyncFailure(candidate);
                } else {
                    // Transient server error - retry
                    candidate.status = 'pending';
                    candidate.attempts++;
                    candidate.lastAttemptTime = Date.now();
                    this.saveQueue();
                    this.settleAnnouncement(candidate.uuid, null, true);
                }
            } catch (e) {
                // Network error (fetch threw) - queue contact for retry with backoff
                console.warn('Contact sync failed due to network error; will retry:', e);
                candidate.status = 'pending';
                candidate.attempts++;
                candidate.lastAttemptTime = Date.now();
                this.saveQueue();
                this.settleAnnouncement(candidate.uuid, null, true);
            }
        },

        retryFailed(uuid) {
            const contact = this.queue.find(c => c.uuid === uuid);
            if (contact) {
                if (this.isFutureTimeError(contact)) {
                    this.restamp(contact);
                }
                contact.status = 'pending';
                contact.attempts = 0;
                contact.restamped = false;
                contact.last_error = null;
                contact.last_error_code = null;
                this.saveQueue();
                void this.syncNext();
            }
        },

        discardFailed(uuid) {
            this.queue = this.queue.filter(c => c.uuid !== uuid);
            this.saveQueue();
            globalThis.Livewire?.dispatch('contact-discarded');
        },

        get isRecalling() {
            return this.recallIndex >= 0;
        },

        get recallableContacts() {
            const contacts = [];

            // Queue items first — newest first (recall walks back in time).
            // Skip entries whose fetch is in flight; the response handler will
            // mutate them and race with the user's edit. The currently-recalled
            // entry (status === 'editing') stays in the list so navigation
            // indices remain stable.
            for (const entry of this.queue) {
                if (entry.status === 'syncing' || entry.status === 'synced') continue;
                contacts.push({
                    source: 'queue',
                    uuid: entry.uuid,
                    id: null,
                    callsign: entry.callsign,
                    exchangeClass: entry.exchange_class,
                    section: entry.section_code || '',
                    fullExchange: `${entry.callsign} ${entry.exchange_class} ${entry.section_code || ''}`.trim(),
                    advanced: this.advancedFromStored(entry),
                });
            }

            // Server-confirmed contacts from the DOM table rows. The desktop
            // table renders oldest → newest, so walk it backwards.
            const rows = [...document.querySelectorAll(String.raw`tr[wire\:key^="contact-"]`)].reverse();
            rows.forEach(row => {
                // Skip deleted rows (they have line-through class) and
                // read-only rows from earlier sessions.
                if (row.classList.contains('line-through') || row.dataset.earlierSession !== undefined) return;
                const callsignCell = row.querySelector('td:nth-child(3)');
                const exchangeClassCell = row.querySelector('td:nth-child(4)');
                const sectionCell = row.querySelector('td:nth-child(5)');
                const wireKey = row.getAttribute('wire:key');
                const contactId = wireKey ? Number.parseInt(wireKey.replace('contact-', '')) : null;
                if (contactId && callsignCell && exchangeClassCell && sectionCell) {
                    const callsign = callsignCell.textContent.trim().split('\n')[0].trim();
                    const exchangeClass = exchangeClassCell.textContent.trim();
                    const section = sectionCell.textContent.trim();
                    contacts.push({
                        source: 'server',
                        uuid: null,
                        id: contactId,
                        callsign,
                        exchangeClass,
                        section,
                        fullExchange: `${callsign} ${exchangeClass} ${section}`,
                        advanced: this.advancedFromStored(JSON.parse(row.dataset.advanced || '{}')),
                    });
                }
            });

            return contacts;
        },

        recallUp(inputEl) {
            const contacts = this.recallableContacts;
            if (contacts.length === 0) return;

            if (this.recallIndex < contacts.length - 1) {
                this.recallIndex++;
            }

            const contact = contacts[this.recallIndex];
            if (contact) {
                this._applyRecallTarget(contact, inputEl);
            }
        },

        recallDown(inputEl) {
            if (this.recallIndex <= 0) {
                this.exitRecall(inputEl);
                return;
            }

            this.recallIndex--;
            const contacts = this.recallableContacts;
            const contact = contacts[this.recallIndex];
            if (contact) {
                this._applyRecallTarget(contact, inputEl);
            }
        },

        /**
         * Tap-to-recall a queued contact by its client-side uuid.
         * No-op if the entry is mid-sync or not found.
         */
        recallByUuid(uuid) {
            const input = document.getElementById('exchange-input');
            if (!input) return;
            const all = this.recallableContacts;
            const idx = all.findIndex(c => c.source === 'queue' && c.uuid === uuid);
            if (idx < 0) return;
            this.recallIndex = idx;
            this._applyRecallTarget(all[idx], input);
            input.focus();
        },

        /**
         * Tap-to-recall a server-confirmed contact by its id.
         * Assumes the contact is present in the DOM's recent-QSO table.
         */
        recallByContactId(id) {
            const input = document.getElementById('exchange-input');
            if (!input) return;
            const all = this.recallableContacts;
            const idx = all.findIndex(c => c.source === 'server' && c.id === id);
            if (idx < 0) return;
            this.recallIndex = idx;
            this._applyRecallTarget(all[idx], input);
            input.focus();
        },

        /**
         * Move the recall pointer to a target contact. Releases any sync lock
         * on the previously recalled queue entry and, if the new target is a
         * queue entry, locks it with status='editing' so syncNext skips it.
         */
        _applyRecallTarget(contact, inputEl) {
            // Release lock on whatever queue entry was previously recalled (if any).
            this._releaseRecallLock();

            inputEl.value = contact.fullExchange;
            this.recalledExchange = contact.fullExchange;
            this.advancedBeforeRecall ??= { ...this.advanced };
            this.advanced = contact.advanced ?? emptyAdvancedFields();

            if (contact.source === 'queue') {
                this.recalledUuid = contact.uuid;
                this.recalledContactId = null;
                const entry = this.queue.find(c => c.uuid === contact.uuid);
                if (entry && entry.status !== 'editing') {
                    entry._prevStatus = entry.status;
                    entry.status = 'editing';
                    this.saveQueue();
                }
            } else {
                this.recalledContactId = contact.id;
                this.recalledUuid = null;
            }
        },

        /**
         * Restore the prior status of the currently recalled queue entry (if any).
         * Called before moving to a new recall target and from exitRecall.
         */
        _releaseRecallLock() {
            if (!this.recalledUuid) return;
            const entry = this.queue.find(c => c.uuid === this.recalledUuid);
            if (entry?.status === 'editing') {
                entry.status = entry._prevStatus ?? 'pending';
                delete entry._prevStatus;
                this.saveQueue();
            }
        },

        exitRecall(inputEl) {
            this._releaseRecallLock();
            this.recallIndex = -1;
            this.recalledContactId = null;
            this.recalledUuid = null;
            this.recalledExchange = '';
            if (this.advancedBeforeRecall) {
                this.advanced = this.advancedBeforeRecall;
                this.advancedBeforeRecall = null;
            }
            if (inputEl) {
                inputEl.value = '';
                const wire = globalThis.Livewire?.find(inputEl.closest(String.raw`[wire\:id]`)?.getAttribute('wire:id'));
                if (wire) {
                    try { wire.set('exchangeInput', ''); } catch { /* best-effort sync */ }
                }
                inputEl.focus();
            }
        },

        deleteRecalled(inputEl) {
            if (!this.isRecalling) return;

            // Queue-sourced delete: drop the entry from the queue.
            if (this.recalledUuid) {
                const uuid = this.recalledUuid;
                // Clear the ref before exitRecall so _releaseRecallLock is a no-op.
                this.recalledUuid = null;
                this.queue = this.queue.filter(c => c.uuid !== uuid);
                this.saveQueue();
                announce(`${this.recalledExchange} deleted`);
                globalThis.Livewire?.dispatch('contact-discarded');
                this.exitRecall(inputEl);
                return;
            }

            // Server-sourced delete: delegate to Livewire.
            if (this.recalledContactId) {
                const contactId = this.recalledContactId;
                const wire = globalThis.Livewire?.find(inputEl.closest(String.raw`[wire\:id]`)?.getAttribute('wire:id'));
                if (wire) {
                    wire.call('deleteContact', contactId);
                }
                this.exitRecall(inputEl);
            }
        },

        async saveRecalled(inputEl) {
            if (!this.isRecalling) return;

            const exchange = inputEl.value.trim();
            if (!exchange) return;

            if (this.recalledUuid) {
                this._saveQueuedEdit(inputEl, exchange);
                return;
            }

            if (this.recalledContactId) {
                await this._saveServerEdit(inputEl, exchange);
            }
        },

        /**
         * Queue-sourced edit: parse client-side, mutate the queue entry in
         * place, clear the sync lock back to 'pending' and kick sync.
         */
        _saveQueuedEdit(inputEl, exchange) {
            const parsed = this.parseExchange(exchange);
            if (!parsed) {
                // parseError is already set by parseExchange; stay in recall mode.
                return;
            }
            const advanced = this.parseAdvancedFields();
            if (!advanced) {
                return;
            }

            const entry = this.queue.find(c => c.uuid === this.recalledUuid);
            if (entry) {
                Object.assign(entry, this.emptyToNull(advanced));
                entry.callsign = parsed.callsign;
                entry.section_id = parsed.section_id;
                entry.section_code = parsed.section_code;
                entry.exchange_class = (parsed.transmitter_count + parsed.class_code).toUpperCase();
                entry.status = 'pending';
                entry.attempts = 0;
                entry.last_error = null;
                entry.lastAttemptTime = 0;
                delete entry._prevStatus;
                this.schedulePendingIndicator(entry);
                this.saveQueue();
                announce(`${entry.callsign} saved`);
            }

            // exitRecall would try to release the lock, but we've already
            // transitioned the entry to 'pending'. Clear recalledUuid first
            // so _releaseRecallLock is a no-op.
            this.recalledUuid = null;
            this.exitRecall(inputEl);
            void this.syncNext();
        },

        /**
         * Server-sourced edit: delegate to Livewire.
         */
        async _saveServerEdit(inputEl, exchange) {
            const advanced = this.parseAdvancedFields();
            if (!advanced) {
                return;
            }
            const contactId = this.recalledContactId;
            const wire = globalThis.Livewire?.find(inputEl.closest(String.raw`[wire\:id]`)?.getAttribute('wire:id'));
            if (!wire) {
                return;
            }
            // Stay in edit mode until the server accepts the edit, so a
            // rejected one keeps its text and shows why.
            let error;
            try {
                error = await wire.call('updateContact', contactId, exchange, this.emptyToNull(advanced));
            } catch {
                error = 'The edit wasn\'t saved. Check the connection and try again.';
            }
            if (error) {
                this.parseError = error;
                return;
            }
            this.parseError = '';
            this.exitRecall(inputEl);
        },

        /**
         * The QSO log's details line for a queued contact. Mirrors
         * AdvancedContactFields::summary().
         */
        queuedSummary(contact) {
            const reports = contact.rst_sent || contact.rst_received
                ? `${contact.rst_sent || '–'}/${contact.rst_received || '–'}`
                : null;
            return [
                contact.frequency_hz ? String(contact.frequency_hz / 1_000_000) : null,
                reports,
                contact.grid_square,
                contact.contact_name,
            ].filter(Boolean).join(' · ');
        },

        /**
         * A short note of what's filled in, shown on the Advanced Fields
         * toggle while the panel is closed.
         */
        get advancedSummary() {
            const a = this.advanced;
            const reports = a.rst_sent || a.rst_received ? `${a.rst_sent || '–'}/${a.rst_received || '–'}` : null;
            return [a.frequency ? `${a.frequency} MHz` : null, reports, a.grid_square, a.contact_name, a.notes ? 'note' : null]
                .filter(Boolean).join(' · ');
        },

        /**
         * Advanced Fields form values from a queued or server contact.
         */
        advancedFromStored(stored) {
            return {
                frequency: stored.frequency_hz ? String(stored.frequency_hz / 1_000_000) : '',
                rst_sent: stored.rst_sent ?? '',
                rst_received: stored.rst_received ?? '',
                grid_square: stored.grid_square ?? '',
                contact_name: stored.contact_name ?? '',
                notes: stored.notes ?? '',
            };
        },

        loadQueue() {
            try {
                const stored = localStorage.getItem(this.storageKey);
                if (stored) {
                    // Synced entries are already on the server; the page load renders them.
                    this.queue = JSON.parse(stored).filter(c => c.status !== 'synced');
                    // Reset any contacts stuck in 'syncing' or 'editing' state
                    // (from page reload mid-sync or mid-edit)
                    this.queue.forEach(c => {
                        if (c.status === 'syncing' || c.status === 'editing') {
                            c.status = 'pending';
                            delete c._prevStatus;
                        }
                    });
                    this.saveQueue();
                }
            } catch (e) {
                // Corrupted or unparseable localStorage data - start with an empty queue
                console.warn('Failed to load contact queue from localStorage; starting fresh:', e);
                this.queue = [];
            }
        },

        saveQueue() {
            try {
                localStorage.setItem(this.storageKey, JSON.stringify(this.queue));
                this.storageFailing = false;
            } catch (e) {
                // localStorage full or unavailable - queue lives in memory only for this session;
                // storageWarningVisible tells the operator while contacts are waiting.
                this.storageFailing = true;
                console.warn('Failed to persist contact queue to localStorage:', e);
            }
        },
    };
}
