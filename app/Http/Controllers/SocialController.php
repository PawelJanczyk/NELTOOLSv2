<?php

namespace App\Http\Controllers;

use App\Models\SocialPost;
use App\Models\SocialSetting;
use App\Services\AiContentService;
use App\Services\DropXl\DropXlBrandScrubber;
use App\Services\DropXl\DropXlCatalogService;
use App\Services\Social\SocialImageRenderer;
use App\Services\Social\MetaClient;
use App\Services\Social\SocialPostService;
use App\Services\Social\SocialPublisher;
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
            'pages' => session('meta_pages', []),
            'canPublish' => SocialPublisher::canPublish($s),
            'reminderTo' => \App\Services\Social\SocialReminder::recipient(),
            'publishLast' => Cache::get(\App\Console\Commands\SocialPublish::LAST_KEY),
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

    public function unapprove(SocialPost $post): RedirectResponse
    {
        if ($post->status !== 'approved' || $post->facebook_post_id || $post->instagram_media_id) {
            return back()->withErrors(['post' => 'Tego posta nie można już cofnąć (został opublikowany albo nie jest zatwierdzony).']);
        }
        $post->update(['status' => 'pending', 'approved_at' => null]);

        return redirect()->to(route('social.index').'#post-'.$post->id)->with('status', 'Cofnięto zatwierdzenie — post nie wyjdzie, dopóki go znów nie zatwierdzisz.');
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

    public function reframe(SocialPost $post, SocialPostService $service): RedirectResponse
    {
        @set_time_limit(120);
        if (! $service->canRerender($post)) {
            return back()->withErrors(['post' => 'Tego posta nie można już zmienić.']);
        }
        try {
            $service->rerender($post);
        } catch (Throwable $e) {
            return back()->withErrors(['post' => 'Nie udało się zrobić nowej grafiki: '.$e->getMessage()]);
        }

        return redirect()->to(route('social.index').'#post-'.$post->id)->with('status', 'Nowa grafika (ramka: '.$post->frame.').');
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
            'reminder_minutes' => ['nullable', 'integer', 'min:5', 'max:600'],
        ]);
        $s = SocialSetting::current();
        $s->fill($data + ['hashtags' => '']);
        $s->enabled = $request->boolean('enabled');
        $s->require_approval = $request->boolean('require_approval');
        $s->reminder_mail = $request->boolean('reminder_mail');
        $s->reminder_minutes = (int) ($data['reminder_minutes'] ?? 60) ?: 60;
        $times = $s->times();
        if ($times === [] || count($times) > 6) {
            return back()->withErrors(['post_times' => 'Podaj od 1 do 6 godzin w formacie GG:MM, np. 09:00, 13:00, 19:00.'])->withInput();
        }
        $s->post_times = implode(', ', $times);
        $s->hashtags = trim((string) ($data['hashtags'] ?? ''));
        $s->save();

        return redirect()->to(route('social.index').'#ustawienia')->with('status', 'Zapisano ustawienia agenta postów.');
    }

    /** Krok 1: token użytkownika systemowego → lista stron (z Instagramem). */
    public function metaToken(Request $request, MetaClient $meta): RedirectResponse
    {
        $data = $request->validate(['meta_token' => ['required', 'string', 'min:20', 'max:2000']]);
        $token = trim($data['meta_token']);
        try {
            $pages = $meta->pages($token);
        } catch (Throwable $e) {
            return redirect()->to(route('social.index').'#meta')->withErrors(['meta' => 'Meta odrzuciła token: '.$e->getMessage()]);
        }
        if ($pages === []) {
            return redirect()->to(route('social.index').'#meta')->withErrors(['meta' => 'Token działa, ale nie widzi żadnej strony na Facebooku. Przypisz stronę NELHOME do użytkownika systemowego (Ustawienia firmy → Użytkownicy systemowi → Przypisz zasoby) i wygeneruj token ponownie.']);
        }
        $s = SocialSetting::current();
        $base = url('/');
        if (! preg_match('#^http://(localhost|127\.|\[::1\])#', $base)) {
            $base = preg_replace('#^http://#', 'https://', $base) ?? $base; // Meta pobiera grafiki po https
        }
        $s->update(['meta_token' => $token, 'public_base_url' => $base]);
        if (count($pages) === 1) {
            return $this->connectPage($s, $pages[0]);
        }
        session()->flash('meta_pages', array_map(fn ($p) => ['id' => $p['id'], 'name' => $p['name'], 'ig' => $p['ig_username']], $pages));

        return redirect()->to(route('social.index').'#meta')->with('status', 'Token działa. Wybierz stronę NELHOME z listy.');
    }

    /** Krok 2 (gdy token widzi kilka stron): wybór strony. */
    public function metaPage(Request $request, MetaClient $meta): RedirectResponse
    {
        $data = $request->validate(['page_id' => ['required', 'string', 'max:64']]);
        $s = SocialSetting::current();
        try {
            $page = collect($meta->pages((string) $s->meta_token))->firstWhere('id', $data['page_id']);
        } catch (Throwable $e) {
            return redirect()->to(route('social.index').'#meta')->withErrors(['meta' => $e->getMessage()]);
        }
        if ($page === null) {
            return redirect()->to(route('social.index').'#meta')->withErrors(['meta' => 'Nie znaleziono tej strony.']);
        }

        return $this->connectPage($s, $page);
    }

    public function metaDisconnect(): RedirectResponse
    {
        SocialSetting::current()->update(['meta_token' => null, 'meta_page_token' => null, 'meta_page_id' => null, 'meta_page_name' => null,
            'ig_user_id' => null, 'ig_username' => null, 'meta_connected_at' => null, 'publish_enabled' => false]);

        return redirect()->to(route('social.index').'#meta')->with('status', 'Odłączono Facebooka i Instagram. Publikacja wyłączona.');
    }

    public function metaPublishing(Request $request): RedirectResponse
    {
        $s = SocialSetting::current();
        $s->update([
            'publish_enabled' => $request->boolean('publish_enabled') && $s->metaConnected(),
            'publish_facebook' => $request->boolean('publish_facebook'),
            'publish_instagram' => $request->boolean('publish_instagram'),
        ]);

        return redirect()->to(route('social.index').'#meta')->with('status', $s->publish_enabled
            ? 'Automatyczna publikacja włączona: zatwierdzone posty wyjdą o swoich godzinach.'
            : 'Automatyczna publikacja wyłączona.');
    }

    /** „Opublikuj teraz” — od razu, bez czekania na godzinę (też ponowna próba po błędzie). */
    public function publishNow(SocialPost $post, SocialPublisher $publisher): RedirectResponse
    {
        @set_time_limit(180);
        if ($post->status === 'pending') {
            $post->update(['status' => 'approved', 'approved_at' => now()]);
        }
        try {
            $post = $publisher->publish($post);
        } catch (Throwable $e) {
            return back()->withErrors(['post' => $e->getMessage()]);
        }

        return $post->status === 'published'
            ? redirect()->to(route('social.index').'#post-'.$post->id)->with('status', 'Opublikowano: '.$post->title)
            : redirect()->to(route('social.index').'#post-'.$post->id)->withErrors(['post' => $post->error_message]);
    }

    /** @param array{id: string, name: string, token: string, ig_id: ?string, ig_username: ?string} $page */
    private function connectPage(SocialSetting $s, array $page): RedirectResponse
    {
        $s->update([
            'meta_page_id' => $page['id'], 'meta_page_name' => $page['name'], 'meta_page_token' => $page['token'],
            'ig_user_id' => $page['ig_id'], 'ig_username' => $page['ig_username'], 'meta_connected_at' => now(),
            'publish_instagram' => $page['ig_id'] !== null && $s->publish_instagram,
        ]);
        $msg = 'Połączono stronę „'.$page['name'].'”'.($page['ig_id'] ? ' i Instagram @'.$page['ig_username'] : '').'.';
        if (! $page['ig_id']) {
            return redirect()->to(route('social.index').'#meta')->with('status', $msg)
                ->withErrors(['meta' => 'Ta strona nie ma połączonego konta firmowego Instagram — posty pójdą tylko na Facebooka, dopóki go nie połączysz (Meta Business Suite → Ustawienia → Konta na Instagramie), potem wklej token ponownie.']);
        }

        return redirect()->to(route('social.index').'#meta')->with('status', $msg.' Włącz „Publikuj automatycznie”, gdy będziesz gotowy.');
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
        return in_array($post->status, ['pending', 'approved', 'failed'], true) && ! $post->facebook_post_id && ! $post->instagram_media_id;
    }
}
