<?php

namespace App\Http\Controllers;

use App\Models\SeoItem;
use App\Models\SeoProposal;
use App\Models\SeoSetting;
use App\Services\DropXl\DropXlCatalogService;
use App\Services\Seo\ClaudeClient;
use App\Services\Seo\SeoAgent;
use App\Services\Seo\SeoAuditor;
use App\Services\Seo\SeoEditor;
use App\Services\Seo\SeoPublisher;
use App\Services\Seo\SeoText;
use App\Services\ShopifyClient;
use App\Services\Social\SocialReminder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

class SeoController extends Controller
{
    public function index(Request $request, ShopifyClient $shopify): View
    {
        $issue = (string) $request->query('problem', '');
        $issue = isset(SeoAuditor::LABELS[$issue]) ? $issue : '';
        $beat = Cache::get(DropXlCatalogService::SCHEDULER_KEY);

        return view('seo.index', [
            'settings' => SeoSetting::current(),
            'pending' => SeoProposal::whereIn('status', ['pending', 'applying'])->latest('id')->get(),
            'history' => SeoProposal::whereNotIn('status', ['pending', 'applying'])->latest('decided_at')->limit(40)->get(),
            'issue' => $issue,
            'items' => $issue === '' ? null : SeoItem::whereNotNull('issues->'.$issue)->orderByDesc('score')->orderBy('id')
                ->paginate(50)->withQueryString()->fragment('audyt'),
            'monthCost' => (float) SeoProposal::where('created_at', '>=', now()->startOfMonth())->sum('cost_pln'),
            'schedulerOk' => $beat !== null && (now()->timestamp - (int) $beat) < 600,
            'writes' => $shopify->writesEnabled(),
            'mailTo' => SocialReminder::recipient(),
            'labels' => SeoAuditor::LABELS,
            'limits' => SeoEditor::LIMITS,
            'models' => ClaudeClient::MODELS,
            'tz' => SeoAgent::TZ,
        ]);
    }

    public function run(): RedirectResponse
    {
        SeoSetting::current()->update(['requested_at' => now()]);

        return redirect()->route('seo.index')->with('status', 'Zlecono sprawdzenie sklepu. Przy kilku tysiącach produktów potrwa to kilka–kilkanaście minut.');
    }

    public function status(): JsonResponse
    {
        return response()->json(['pending' => SeoSetting::current()->requested_at !== null]);
    }

    public function approve(Request $request, SeoProposal $proposal, SeoEditor $editor, SeoPublisher $publisher): RedirectResponse
    {
        $data = $request->validate([
            'fields' => ['required', 'array'],
            'fields.*' => ['string', Rule::in(array_keys($proposal->after))],
            'title' => ['nullable', 'string'], 'intro' => ['nullable', 'string'],
            'seo_title' => ['nullable', 'string'], 'seo_description' => ['nullable', 'string'],
            'alts' => ['nullable', 'array'], 'alts.*' => ['nullable', 'string'],
        ], ['fields.required' => 'Zaznacz przynajmniej jedno pole do zapisania.']);
        if ($proposal->status !== 'pending') {
            return back()->withErrors(['seo' => 'Ta propozycja nie czeka już na decyzję.']);
        }

        // Paweł mógł poprawić tekst w formularzu.
        $after = $proposal->after;
        $problems = [];
        foreach ($data['fields'] as $field) {
            if ($field === 'alts') {
                foreach ($after['alts'] as $id => $alt) {
                    $after['alts'][$id] = trim((string) ($data['alts'][$id] ?? $alt));
                    $problems = array_merge($problems, $editor->problems(['alt' => $after['alts'][$id]]));
                }
            } else {
                $after[$field] = SeoText::tidy((string) ($data[$field] ?? ''));
                $problems = array_merge($problems, $editor->problems([$field => $after[$field]]));
            }
        }
        if ($problems !== []) {
            return $this->to($proposal)->withErrors(['seo' => implode(' ', $problems)])->withInput(['proposal' => $proposal->id] + $request->input());
        }
        $proposal->update(['after' => $after]);
        try {
            $publisher->apply($proposal, $data['fields']);
        } catch (Throwable $e) {
            return $this->to($proposal)->withErrors(['seo' => 'Zapis w sklepie: '.$e->getMessage()]);
        }

        return redirect()->route('seo.index')->with('status', 'Zapisano w sklepie: '.$proposal->product_title.'. Zmianę możesz cofnąć w historii na dole strony.');
    }

    public function reject(SeoProposal $proposal): RedirectResponse
    {
        if (SeoProposal::whereKey($proposal->id)->where('status', 'pending')->update(['status' => 'rejected', 'decided_at' => now()]) !== 1) {
            return back()->withErrors(['seo' => 'Ta propozycja nie czeka już na decyzję.']);
        }

        return redirect()->route('seo.index')->with('status', 'Odrzucono. Ten produkt nie wróci przez '.SeoSetting::current()->repeat_days.' dni.');
    }

    public function revert(SeoProposal $proposal, SeoPublisher $publisher): RedirectResponse
    {
        try {
            $skipped = $publisher->revert($proposal);
        } catch (Throwable $e) {
            return back()->withErrors(['seo' => 'Cofanie: '.$e->getMessage()]);
        }

        return redirect()->route('seo.index')->with('status', 'Przywrócono poprzednie teksty: '.$proposal->product_title.'.'
            .($skipped === [] ? '' : ' Bez zmian zostały pola zmienione później w sklepie: '.implode(', ', $skipped).'.'));
    }

    public function saveSettings(Request $request, ClaudeClient $claude): RedirectResponse
    {
        $data = $request->validate([
            'run_time' => ['required', 'date_format:H:i'],
            'daily_proposals' => ['required', 'integer', 'min:1', 'max:10'],
            'repeat_days' => ['required', 'integer', 'min:7', 'max:365'],
            'model' => ['required', Rule::in(array_keys(ClaudeClient::MODELS))],
            'claude_key' => ['nullable', 'string', 'max:300'],
        ]);
        $s = SeoSetting::current();
        $key = trim((string) ($data['claude_key'] ?? ''));
        unset($data['claude_key']);
        $s->fill($data + ['enabled' => $request->boolean('enabled'), 'notify_mail' => $request->boolean('notify_mail')]);
        if ($key !== '') {
            try {
                $error = $claude->checkKey($key, $s->model);
            } catch (Throwable $e) {
                $error = 'Nie udało się połączyć z Claude, żeby sprawdzić klucz.';
            }
            if ($error !== null) {
                return redirect()->to(route('seo.index').'#ustawienia')->withErrors(['claude_key' => $error])->withInput($request->except('claude_key'));
            }
            $s->claude_key = $key;
        }
        $s->save();

        return redirect()->to(route('seo.index').'#ustawienia')->with('status', 'Zapisano ustawienia agenta SEO.'.($key !== '' ? ' Klucz Claude działa.' : ''));
    }

    private function to(SeoProposal $proposal): RedirectResponse
    {
        return redirect()->to(route('seo.index').'#propozycja-'.$proposal->id);
    }
}
