<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class BirthdayMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $nombre = 'Joel Lopez',
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '🎉 ¡Feliz Cumpleaños, ' . $this->nombre . '! 🎂',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.birthday',
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
