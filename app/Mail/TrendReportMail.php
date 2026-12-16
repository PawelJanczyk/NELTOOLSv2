<?php

namespace App\Mail;

use App\Models\TrendReport;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class TrendReportMail extends Mailable
{
    use Queueable;

    public function __construct(public TrendReport $report) {}

    public function envelope(): Envelope
    {
        $when = $this->report->created_at->setTimezone('Europe/Warsaw')->format('d.m H:i');

        return new Envelope(subject: "NELHOME — trendy zakupowe ({$when})");
    }

    public function content(): Content
    {
        return new Content(view: 'mail.trend-report');
    }
}
