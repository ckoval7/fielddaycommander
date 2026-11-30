<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

use App\Models\User;
use App\Notifications\UserInvitation;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;

function renderInvitation(): string
{
    $user = User::factory()->make();

    return (string) (new UserInvitation('token', 'Admin'))->toMail($user)->render();
}

test('emails carry the logo and the product name, never the framework name', function (): void {
    config(['app.name' => 'Hilltop ARC Logger']);

    expect(renderInvitation())
        ->toContain(asset('images/logo.png'))
        ->toContain('Field Day Commander')
        ->toContain('73,')
        ->not->toContain('Hilltop ARC Logger')
        ->not->toContain('Laravel')
        ->not->toContain('Regards');
});

test('emails use the brand colors', function (): void {
    expect(renderInvitation())->toContain('#1d47ae');
});

test('error-level emails greet plainly instead of "Whoops"', function (): void {
    $mail = (new MailMessage)->error()->line('Something failed.');

    expect((string) $mail->render())
        ->toContain('Hello,')
        ->not->toContain('Whoops');
});

test('the footer links to the app and leaves out privacy and terms by default', function (): void {
    url()->forceRootUrl('http://club.example');

    $html = renderInvitation();

    expect($html)
        ->toContain('>Field Day Commander</a>')
        ->toContain('href="http://club.example"')
        ->not->toContain('>Privacy<')
        ->not->toContain('>Terms<');
});

test('a hosting service can relabel the footer and add privacy and terms links', function (): void {
    config(['branding.mail_footer' => [
        'text' => 'Hosted Field Day Commander',
        'privacy_url' => 'https://host.example/privacy',
        'terms_url' => 'https://host.example/terms',
    ]]);

    $mail = (new UserInvitation('token', 'Admin'))->toMail(User::factory()->make());
    $html = (string) $mail->render();
    $text = (string) app(Markdown::class)->renderText($mail->markdown, $mail->data());

    expect($html)
        ->toContain('Hosted Field Day Commander')
        ->toContain('href="https://host.example/privacy"')
        ->toContain('href="https://host.example/terms"')
        ->and($text)
        ->toContain('Privacy: https://host.example/privacy')
        ->toContain('Terms: https://host.example/terms');
});
