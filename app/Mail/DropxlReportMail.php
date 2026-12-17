<?php

namespace App\Mail;

use App\Models\DropxlReport;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class DropxlReportMail extends Mailable
{
    public function __construct(public DropxlReport $report) {}

    public function envelope(): Envelope
    {
        $s = $this->report->summary ?? [];

        return new Envelope(subject: 'NELHOME — import DropXL: dodano '.(int) ($s['created'] ?? 0)
            .', pominięto '.(int) ($s['skipped'] ?? 0).', błędy '.(int) ($s['failed'] ?? 0));
    }

    public function content(): Content
    {
        return new Content(view: 'mail.dropxl-report');
    }
}
