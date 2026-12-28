<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Str;

/** Plain text, because the name is typed by the user and could otherwise put links in an admin's inbox. */
class PeriocularNeedsAdminMail extends Mailable
{
    public string $name;

    public string $nim;

    public function __construct(User $user, public string $reason)
    {
        $this->name = Str::squish($user->name);
        $this->nim = Str::squish((string) $user->nim) ?: '-';
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Pendaftaran mata perlu diperiksa');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.periocular-needs-admin');
    }
}
