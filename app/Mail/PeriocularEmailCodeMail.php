<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Sent while the user waits for the code, so it is not queued. */
class PeriocularEmailCodeMail extends Mailable
{
    public function __construct(public string $code, public int $minutes, public bool $isLogin = false) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->code} adalah kode ".($this->isLogin ? 'masuk ke akunmu' : 'pendaftaran matamu'));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.periocular-email-code');
    }
}
