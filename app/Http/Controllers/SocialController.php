<?php

namespace App\Http\Controllers;

use App\Models\SocialPost;
use App\Models\SocialSetting;
use App\Services\AiContentService;
use App\Services\DropXl\DropXlBrandScrubber;
use App\Services\DropXl\DropXlCatalogService;
use App\Services\Social\SocialImageRenderer;
use App\Services\Social\SocialPostService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class SocialController extends Controller
{
    public function index(AiContentService $ai): View
    {
        $today = now()->setTimezone(SocialPostService::TZ)->toDateString();
        $s = SocialSetting::current();
        $beat = Cache::get(DropXlCatalogService::SCHEDULER_KEY);

        return view('social.index', [
            'settings' => $s,
            'today' => SocialPost::where('post_date', '>=', $today)->whereNotIn('status', ['replaced'])
                ->orderBy('scheduled_for')->get(),
            'history' => SocialPost::where('post_date', '<', $today)->whereNotIn('status', ['replaced'])
                ->orderByDesc('scheduled_for')->limit(30)->get(),
            'monthCost' => (float) SocialPost::where('created_at', '>=', now()->startOfMonth())->sum('cost_pln'),
            'gd' => SocialImageRenderer::available(),
            'ai' => $ai->isConfigured(),
            'schedulerOk' => $beat !== null && (now()->timestamp - (int) $beat) < 600,
            'tz' => SocialPostService::TZ,
        ]);
    }

    public function prepare(): RedirectResponse
    {
        SocialSetting::current()->update(['prepare_requested_at' => now()]);

        return redirect()->route('social.index')->with('status', 'Zlecono przygotowanie postów. Potrwa ok. 1–2 minuty — strona odświeży się sama.');
    }

    public function status(): JsonResponse
    {
        return response()->json(['pending' => SocialSetting::current()->prepare_requested_at !== null]);
    }

    public function update(Request $request, SocialPost $post, DropXlBrandScrubber $scrubber): RedirectResponse
    {
        $data = $request->validate(['caption' => ['required', 'string', 'max:2000'], 'hashtags' => ['nullable', 'string', 'max:500']]);
        if (! $this->editable($post)) {
            return back()->withErrors(['post' => 'Tego posta nie można już edytować.']);
        }
        if ($scrubber->containsBrand($data['caption'].' '.($data['hashtags'] ?? ''))) {
            return back()->withErrors(['post' => 'Treść zawiera nazwę hurtowni — usuń ją.'])->withInput();
        }
        $post->update(['caption' => trim($data['caption']), 'hashtags' => trim((string) ($data['hashtags'] ?? ''))]);

        return redirect()->to(route('social.index').'#post-'.$post->id)->with('status', 'Zapisano treść posta.');
    }

    public function approve(SocialPost $post): RedirectResponse
    {
        if (! in_array($post->status, ['pending', 'failed'], true)) {
            return back()->withErrors(['post' => 'Ten post nie czeka na akceptację.']);
        }
        $post->update(['status' => 'approved', 'approved_at' => now(), 'error_message' => null]);

        return redirect()->to(route('social.index').'#post-'.$post->id)->with('status', 'Zatwierdzono post na '.$post->scheduled_for?->setTimezone(SocialPostService::TZ)->format('H:i').'.');
    }

    public function skip(SocialPost $post): RedirectResponse
    {
        if (! $this->editable($post)) {
            return back()->withErrors(['post' => 'Tego posta nie można już pominąć.']);
        }
        $post->update(['status' => 'skipped']);

        return redirect()->route('social.index')->with('status', 'Pominięto post. Ten produkt nie wróci przez najbliższe dni.');
    }

    public function replace(SocialPost $post, SocialPostService $service): RedirectResponse
    {
        @set_time_limit(180);
        try {
            $new = $service->replace($post);
        } catch (Throwable $e) {
            return back()->withErrors(['post' => 'Nie udało się zamienić produktu: '.$e->getMessage()]);
        }

        return redirect()->to(route('social.index').'#post-'.$new->id)->with('status', 'Nowy produkt: '.$new->title);
    }

    public function rewrite(SocialPost $post, SocialPostService $service): RedirectResponse
    {
        @set_time_limit(120);
        if (! $this->editable($post)) {
            return back()->withErrors(['post' => 'Tego posta nie można już zmienić.']);
        }
        try {
            $service->rewrite($post);
        } catch (Throwable $e) {
            return back()->withErrors(['post' => 'Nie udało się napisać nowej treści: '.$e->getMessage()]);
        }

        return redirect()->to(route('social.index').'#post-'.$post->id)->with('status', 'Napisano nową treść.');
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'post_times' => ['required', 'string', 'max:64'],
            'prepare_time' => ['required', 'date_format:H:i'],
            'min_stock' => ['required', 'integer', 'min:1', 'max:1000'],
            'repeat_days' => ['required', 'integer', 'min:1', 'max:365'],
            'free_shipping_from' => ['required', 'integer', 'min:0', 'max:100000'],
            'store_url' => ['required', 'url', 'max:191'],
            'hashtags' => ['nullable', 'string', 'max:500'],
        ]);
        $s = SocialSetting::current();
        $s->fill($data + ['hashtags' => '']);
        $s->enabled = $request->boolean('enabled');
        $s->require_approval = $request->boolean('require_approval');
        $times = $s->times();
        if ($times === [] || count($times) > 6) {
            return back()->withErrors(['post_times' => 'Podaj od 1 do 6 godzin w formacie GG:MM, np. 09:00, 13:00, 19:00.'])->withInput();
        }
        $s->post_times = implode(', ', $times);
        $s->hashtags = trim((string) ($data['hashtags'] ?? ''));
        $s->save();

        return redirect()->to(route('social.index').'#ustawienia')->with('status', 'Zapisano ustawienia agenta postów.');
    }

    /** Publiczna grafika (bez logowania) — Facebook i Instagram pobierają obraz z tego adresu. */
    public function image(string $token): BinaryFileResponse
    {
        $post = SocialPost::where('image_token', $token)->firstOrFail();
        $path = $post->imagePath();
        abort_unless($path && is_file($path), 404);

        return response()->file($path, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'public, max-age=86400']);
    }

    private function editable(SocialPost $post): bool
    {
        return in_array($post->status, ['pending', 'approved', 'failed'], true);
    }
}
