{{--
    SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
    SPDX-License-Identifier: GPL-3.0-or-later

    Share dialog for a GOTA operator's certificate, used on the GOTA logging
    screen and on Reports. Opened by dispatching gota-certificate-open with
    the share payload from the page's gotaCertificateShare(); Send calls the
    page's emailGotaCertificate(). Ignored by Livewire so a re-render can't
    close it while it's open.
--}}
<div wire:ignore x-data="gotaCertificate" x-on:gota-certificate-open.window="$event.detail && open($event.detail)">
    <dialog x-ref="dialog" class="modal modal-bottom sm:modal-middle" aria-labelledby="gota-certificate-title">
        <div class="modal-box max-h-[90dvh] overflow-y-auto overscroll-contain pb-[max(1.5rem,env(safe-area-inset-bottom))]">
            <form method="dialog">
                <button class="btn btn-sm btn-circle btn-ghost absolute end-2 top-2 pointer-coarse:min-h-11 pointer-coarse:min-w-11" aria-label="Close">
                    <x-icon name="phosphor-x" class="w-5 h-5" />
                </button>
            </form>

            <h3 id="gota-certificate-title" class="text-lg font-bold pe-10">
                Certificate for <span x-text="certificate?.name"></span>
            </h3>

            <div class="mt-4 flex flex-col gap-2">
                <button
                    type="button"
                    x-show="canShare"
                    class="btn btn-primary w-full"
                    x-bind:disabled="preparing || !file"
                    x-on:click="share()"
                >
                    <x-icon name="phosphor-share-network" class="w-5 h-5" />
                    <span x-text="preparing ? 'Preparing PDF…' : 'Share'"></span>
                </button>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                    <a x-bind:href="certificate?.url" target="_blank" rel="noopener" class="btn w-full">
                        <x-icon name="phosphor-printer" class="w-5 h-5" />
                        Open to print
                    </a>
                    <a x-bind:href="certificate?.url" x-bind:download="certificate?.filename" class="btn w-full">
                        <x-icon name="phosphor-download-simple" class="w-5 h-5" />
                        Download
                    </a>
                </div>
            </div>

            <div class="mt-5 border-t border-base-300 pt-4">
                <label for="gota-certificate-email" class="label text-sm font-semibold">Operator’s email (optional)</label>
                <input
                    id="gota-certificate-email"
                    type="email"
                    autocomplete="off"
                    inputmode="email"
                    autocapitalize="off"
                    spellcheck="false"
                    class="input w-full mt-1"
                    placeholder="name@example.com"
                    x-model="email"
                    enterkeyhint="send"
                    x-on:keydown.enter.prevent="certificate?.can_email && send()"
                />
                <div class="grid grid-cols-1 gap-2 mt-2" x-bind:class="certificate?.can_email && 'sm:grid-cols-2'">
                    <button
                        type="button"
                        x-show="certificate?.can_email"
                        class="btn btn-primary w-full"
                        x-bind:disabled="sending || email.trim() === ''"
                        x-on:click="send()"
                    >
                        <x-icon name="phosphor-paper-plane-tilt" class="w-5 h-5" />
                        <span x-text="sending ? 'Sending…' : 'Send'"></span>
                    </button>
                    <a x-bind:href="mailtoUrl" class="btn btn-outline w-full">
                        <x-icon name="phosphor-envelope-simple" class="w-5 h-5" />
                        Write an email
                    </a>
                </div>
                <p class="text-sm text-base-content/70 mt-2" x-show="certificate?.can_email">
                    Send emails the PDF from this server. Write an email opens a draft in your mail app. Download and attach the PDF to the draft.
                </p>
                <p class="text-sm text-base-content/70 mt-2" x-show="!certificate?.can_email">
                    Write an email opens a draft in your mail app. Download and attach the PDF to the draft.
                </p>
                <p x-show="notice" x-text="notice" class="text-sm text-success mt-2 flex items-center gap-1" role="status"></p>
            </div>

            <p x-show="message" x-text="message" class="text-sm text-error mt-3" role="alert"></p>
        </div>
        <form method="dialog" class="modal-backdrop">
            <button>close</button>
        </form>
    </dialog>
</div>
