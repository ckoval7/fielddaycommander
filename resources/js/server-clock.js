// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Server Clock - one shared, server-anchored clock for every countdown and
 * clock on the page.
 *
 * The header countdown and the dashboard timer used to keep their own clocks,
 * each anchored to a whole-second server time and ticking on its own interval,
 * so they could read a second or two apart and change digits at different
 * moments. Here there's one offset from the server clock, kept to the
 * millisecond, and one tick timed to the start of each server second, so
 * every subscriber reads the same time in the same tick.
 *
 * sync(serverNowMs)  anchor to the server time a render was computed at
 * now()              the current server time in milliseconds
 * onSecond(fn)       call fn(nowMs) right away and on every server second;
 *                    returns a function that unsubscribes
 */
const subscribers = new Set();
let offsetMs = 0;
let timeoutId = null;

function now() {
    return Date.now() + offsetMs;
}

function scheduleTick() {
    if (timeoutId !== null) {
        clearTimeout(timeoutId);
    }

    // Wake just after the next server second begins, so floor() lands on it.
    const delay = 1000 - (now() % 1000) + 5;
    timeoutId = setTimeout(tick, delay);
}

function tick() {
    timeoutId = null;
    const current = now();
    subscribers.forEach((fn) => fn(current));

    if (subscribers.size > 0) {
        scheduleTick();
    }
}

function sync(serverNowMs) {
    const parsed = typeof serverNowMs === 'string' ? Date.parse(serverNowMs) : Number(serverNowMs);
    if (!Number.isFinite(parsed)) {
        return;
    }

    offsetMs = parsed - Date.now();

    // Realign the shared tick to the new offset and repaint everyone at once.
    if (subscribers.size > 0) {
        tick();
    }
}

function onSecond(fn) {
    subscribers.add(fn);
    fn(now());

    if (timeoutId === null) {
        scheduleTick();
    }

    return () => {
        subscribers.delete(fn);
        if (subscribers.size === 0 && timeoutId !== null) {
            clearTimeout(timeoutId);
            timeoutId = null;
        }
    };
}

// Background tabs throttle timers, so catch up as soon as the tab is shown.
if (typeof document !== 'undefined') {
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && subscribers.size > 0) {
            tick();
        }
    });
}

export const serverClock = { now, sync, onSecond };
