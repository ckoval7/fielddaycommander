// SPDX-FileCopyrightText: 2026 Corey Koval <ckoval7@gmail.com>
// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * GOTA Certificate - Alpine.js component for the certificate share dialog
 * on the GOTA logging screen and on Reports.
 *
 * open(certificate) takes what the page's gotaCertificateShare() returns:
 * { url, filename, name, subject, body, can_email }, plus `operator` on
 * Reports, where Send has to say whose certificate to email.
 *
 * The phone share sheet (Web Share with a file) only exists on HTTPS, and
 * Safari only allows navigator.share() straight from a tap, so the PDF is
 * fetched when the dialog opens and the Share button hands over the file
 * that is already in memory. On plain HTTP the dialog offers open, download
 * and an email draft instead; mailto can't attach files, so the draft asks
 * the sender to attach the downloaded certificate. When the server can send
 * mail, Send emails the PDF as an attachment instead.
 */
export default function gotaCertificate() {
    return {
        certificate: null,
        file: null,
        preparing: false,
        canShare: false,
        email: '',
        message: '',
        notice: '',
        sending: false,

        open(certificate) {
            this.certificate = certificate;
            this.file = null;
            this.email = '';
            this.message = '';
            this.notice = '';
            this.canShare = globalThis.isSecureContext && typeof navigator.canShare === 'function';
            this.$refs.dialog.showModal();

            if (this.canShare) {
                void this.prepareFile();
            }
        },

        async prepareFile() {
            this.preparing = true;

            try {
                const response = await fetch(this.certificate.url, { credentials: 'same-origin' });

                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }

                const file = new File([await response.blob()], this.certificate.filename, { type: 'application/pdf' });
                this.canShare = navigator.canShare({ files: [file] });
                this.file = this.canShare ? file : null;
            } catch {
                this.canShare = false;
            } finally {
                this.preparing = false;
            }
        },

        async share() {
            if (!this.file) {
                return;
            }

            try {
                await navigator.share({
                    files: [this.file],
                    title: this.certificate.subject,
                    text: this.certificate.body,
                });
            } catch (error) {
                if (error.name !== 'AbortError') {
                    this.message = 'Couldn’t share the PDF. Download it, then attach it in your email or messaging app.';
                }
            }
        },

        async send() {
            if (this.sending || this.email.trim() === '') {
                return;
            }

            this.sending = true;
            this.message = '';
            this.notice = '';

            try {
                const operator = this.certificate.operator ? [this.certificate.operator] : [];
                const result = await this.$wire.emailGotaCertificate(this.email, ...operator);

                if (result.ok) {
                    this.notice = result.message;
                } else {
                    this.message = result.message;
                }
            } catch {
                this.message = 'Couldn’t send the email. Check your connection, then try again.';
            } finally {
                this.sending = false;
            }
        },

        get mailtoUrl() {
            if (!this.certificate) {
                return '#';
            }

            const query = new URLSearchParams({
                subject: this.certificate.subject,
                body: this.certificate.body,
            }).toString().replaceAll('+', '%20');

            return `mailto:${encodeURIComponent(this.email.trim())}?${query}`;
        },
    };
}
