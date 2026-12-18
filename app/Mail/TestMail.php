<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class TestMail extends Mailable
{
    public function envelope(): Envelope
    {
        return new Envelope(subject: 'NELHOME — test poczty z tools.kalame.pl');
    }

    public function content(): Content
    {
        return new Content(htmlString: '<p style="font-family:Arial,sans-serif">Działa! Ten e-mail wysłał panel tools.kalame.pl. Raporty (trendy, import DropXL) będą przychodzić na ten adres.</p>');
    }
}
