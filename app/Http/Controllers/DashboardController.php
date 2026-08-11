<?php

namespace App\Http\Controllers;

use App\Models\SyncRun;
use App\Models\SyncSetting;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(): View
    {
        $settings = SyncSetting::current();
        $lastRun = SyncRun::latest('id')->first();
        $recentRuns = SyncRun::latest('id')->limit(5)->get();

        $nextRun = null;
        if ($settings->schedule_enabled) {
            $times = array_filter([$settings->schedule_time_1, $settings->schedule_time_2]);
            sort($times);
            $now = now()->format('H:i');
            foreach ($times as $t) {
                if ($t > $now) {
                    $nextRun = 'dziś '.$t;
                    break;
                }
            }
            $nextRun ??= 'jutro '.($times[0] ?? '—');
        }

        return view('dashboard', compact('settings', 'lastRun', 'recentRuns', 'nextRun'));
    }
}
