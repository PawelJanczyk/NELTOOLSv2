<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

class SocialReminderMail extends Mailable
{
    /** @param Collection<int, \App\Models\SocialPost> $posts */
    public function __construct(public Collection $posts, public string $kind = 'morning') {}

    public function envelope(): Envelope
    {
        $n = $this->posts->count();
        if ($this->kind === 'soon') {
            $first = $this->posts->first();

            return new Envelope(subject: 'NELHOME — post na '.$first->scheduled_for?->setTimezone('Europe/Warsaw')->format('H:i').' czeka na zatwierdzenie');
        }

        return new Envelope(subject: 'NELHOME — '.$n.' '.($n === 1 ? 'post czeka' : ($n < 5 ? 'posty czekają' : 'postów czeka')).' na zatwierdzenie');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.social-reminder');
    }
}
