<?php

namespace App\Console\Commands;

use App\Models\TrendReport;
use App\Services\Trends\TrendReportService;
use Illuminate\Console\Command;

class TrendsReport extends Command
{
    protected $signature = 'trends:report {--queued : Wykonaj raport zlecony przyciskiem w panelu} {--no-mail : Bez wysyłki e-maila}';

    protected $description = 'Agent trendów: Google Trends + sprzedaż + AI → tematy dopasowane do katalogu DropXL (raport w panelu i e-mail)';

    public function handle(TrendReportService $service): int
    {
        @set_time_limit(0);

        $report = null;
        if ($this->option('queued')) {
            $report = TrendReport::where('status', 'queued')->oldest()->first();
            if ($report === null) {
                $this->line('Brak zleconych raportów.');

                return self::SUCCESS;
            }
        }

        $report = $service->run($report, ! $this->option('no-mail'), fn (string $m) => $this->line($m));
        if ($report->status === 'completed') {
            $this->info('Gotowe: raport #'.$report->id.', tematów: '.$report->topics()->count().'.');

            return self::SUCCESS;
        }
        $this->error('Raport nieudany: '.$report->error_message);

        return self::FAILURE;
    }
}
