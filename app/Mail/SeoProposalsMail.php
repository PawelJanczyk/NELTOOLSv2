<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

class SeoProposalsMail extends Mailable
{
    /** @param Collection<int, \App\Models\SeoProposal> $proposals */
    public function __construct(public Collection $proposals) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'NELHOME: propozycje SEO do zatwierdzenia ('.$this->proposals->count().')');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.seo-proposals');
    }
}
