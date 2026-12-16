<?php

namespace App\Http\Controllers;

use App\Models\DropxlPick;
use App\Models\GoogleConnection;
use App\Models\TrendKeyword;
use App\Models\TrendReport;
use App\Models\TrendSetting;
use App\Services\Google\GoogleAuth;
use App\Services\Trends\TrendReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TrendController extends Controller
{
    public function index(Request $request): View
    {
        $report = $request->filled('raport')
            ? TrendReport::with('topics')->findOrFail((int) $request->input('raport'))
            : TrendReport::with('topics')->where('status', 'completed')->latest('id')->first();

        $picked = DropxlPick::pluck('sku')->flip();

        return view('trends.index', [
            'report' => $report,
            'pending' => TrendReport::whereIn('status', ['queued', 'running'])->latest('id')->first(),
            'lastFailed' => TrendReport::where('status', 'failed')->where('id', '>', (int) ($report?->id))->latest('id')->first(),
            'history' => TrendReport::latest('id')->limit(14)->get(['id', 'status', 'trigger', 'created_at', 'cost_pln', 'emailed_at']),
            'picked' => $picked,
            'pickedCount' => $picked->count(),
            'settings' => TrendSetting::current(),
            'mailConfigured' => TrendReportService::mailConfigured(),
            'google' => $google = GoogleConnection::current(),
            'googleOptions' => GoogleController::options(app(GoogleAuth::class), $google),
            'mailer' => (string) config('mail.default'),
            'mailFrom' => (string) config('mail.from.address'),
            'monthCost' => (float) TrendReport::where('created_at', '>=', now()->startOfMonth())->sum('cost_pln'),
        ]);
    }

    public function refresh(): RedirectResponse
    {
        if (! TrendReport::whereIn('status', ['queued', 'running'])->exists()) {
            TrendReport::create(['status' => 'queued', 'trigger' => 'manual']);
        }

        return redirect()->route('trends.index')->with('status', 'Zlecono nowy raport. Będzie gotowy za ok. 1–3 minuty — strona odświeży się sama.');
    }

    public function status(): JsonResponse
    {
        $p = TrendReport::whereIn('status', ['queued', 'running'])->latest('id')->first();

        return response()->json(['pending' => $p !== null, 'status' => $p?->status]);
    }

    /** "Dodaj do wyboru" — zaznaczone produkty trafiają do wyboru DropXL (import nadal uruchamiany ręcznie). */
    public function pick(Request $request): RedirectResponse
    {
        $data = $request->validate(['sku' => ['array'], 'sku.*' => ['string', 'max:64']]);
        $added = 0;
        foreach (array_unique($data['sku'] ?? []) as $sku) {
            $added += DropxlPick::firstOrCreate(['sku' => $sku])->wasRecentlyCreated ? 1 : 0;
        }

        return redirect()->to(url()->previous())->with('status',
            "Dodano do wyboru DropXL: {$added}. Razem wybranych do importu: ".DropxlPick::count().'. Import zrobisz w DropXL → Import do Shopify.');
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'report_times' => ['required', 'string', 'max:64'],
            'email' => ['nullable', 'email', 'max:191'],
            'keywords' => ['nullable', 'string', 'max:20000'],
            'google_trends_enabled' => ['nullable', 'boolean'],
            'enabled' => ['nullable', 'boolean'],
        ]);
        $s = TrendSetting::current();
        $s->fill([
            'report_times' => $data['report_times'],
            'email' => $data['email'] ?? null,
            'keywords' => $data['keywords'] ?? '',
            'google_trends_enabled' => $request->boolean('google_trends_enabled'),
            'enabled' => $request->boolean('enabled'),
        ]);
        if ($s->times() === []) {
            return back()->withErrors(['report_times' => 'Podaj godziny w formacie GG:MM, np. 07:00, 15:00.'])->withInput();
        }
        $s->report_times = implode(', ', $s->times());
        $s->save();

        // Frazy usunięte z listy nie powinny dalej trafiać do raportu.
        TrendKeyword::whereNotIn('keyword', $s->keywordList() ?: ['__none__'])->delete();

        return redirect()->route('trends.index', ['#ustawienia'])->with('status', 'Zapisano ustawienia agenta trendów.');
    }

    public function testMail(TrendReportService $service): RedirectResponse
    {
        $s = TrendSetting::current();
        $report = TrendReport::where('status', 'completed')->latest('id')->first();
        if (! $s->email || ! $report) {
            return back()->withErrors(['mail' => 'Brak adresu e-mail albo jeszcze żadnego gotowego raportu.']);
        }
        if (! TrendReportService::mailConfigured()) {
            return back()->withErrors(['mail' => 'Serwer nie ma skonfigurowanej wysyłki e-maili (MAIL_MAILER = '.config('mail.default').'). Raport jest dostępny tylko w panelu.']);
        }

        return $service->mail($report, $s->email)
            ? back()->with('status', 'Wysłano raport na '.$s->email.'.')
            : back()->withErrors(['mail' => 'Nie udało się wysłać: '.$report->refresh()->email_error]);
    }
}
