<?php

namespace App\Http\Controllers;

use App\Models\GoogleConnection;
use App\Services\Google\GoogleAuth;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/** Połączenie z Google (Merchant Center + Search Console) — tylko odczyt danych do raportu trendów. */
class GoogleController extends Controller
{
    public const OPTIONS_CACHE = 'neltools:google_options';

    public function saveClient(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:255', 'regex:/\.apps\.googleusercontent\.com$/'],
            'client_secret' => ['nullable', 'string', 'max:255'],
        ], ['client_id.regex' => 'Identyfikator klienta powinien kończyć się na .apps.googleusercontent.com — skopiuj go jeszcze raz z Google Cloud.']);

        $c = GoogleConnection::current();
        $secret = trim((string) ($data['client_secret'] ?? ''));
        if ($secret === '' && ! $c->client_secret) {
            return back()->withErrors(['client_secret' => 'Wklej też „Tajny klucz klienta” (Client secret).']);
        }
        $changed = trim($data['client_id']) !== (string) $c->client_id;
        $c->update(array_filter([
            'client_id' => trim($data['client_id']),
            'client_secret' => $secret !== '' ? $secret : null,
        ], fn ($v) => $v !== null) + ($changed ? ['refresh_token' => null, 'access_token' => null, 'connected_at' => null] : []));

        return redirect()->to(route('trends.index').'#google')->with('status', 'Zapisano dane klienta Google. Teraz kliknij „Połącz z Google”.');
    }

    public function connect(Request $request, GoogleAuth $auth): RedirectResponse
    {
        $c = GoogleConnection::current();
        if (! $c->hasClient()) {
            return redirect()->to(route('trends.index').'#google')->withErrors(['google' => 'Najpierw wklej Client ID i Client secret (krok 4).']);
        }
        $state = Str::random(40);
        $request->session()->put('google_oauth_state', $state);

        return redirect()->away($auth->authUrl($c, $state));
    }

    public function callback(Request $request, GoogleAuth $auth): RedirectResponse
    {
        $back = route('trends.index').'#google';
        $expected = (string) $request->session()->pull('google_oauth_state', '');
        if ($expected === '' || ! hash_equals($expected, (string) $request->query('state'))) {
            return redirect()->to($back)->withErrors(['google' => 'Logowanie Google wygasło lub zostało przerwane — kliknij „Połącz z Google” jeszcze raz.']);
        }
        if ($request->filled('error')) {
            return redirect()->to($back)->withErrors(['google' => 'Google: nie udzielono dostępu ('.$request->query('error').').']);
        }

        $c = GoogleConnection::current();
        try {
            $auth->exchangeCode($c, (string) $request->query('code'));
        } catch (Throwable $e) {
            return redirect()->to($back)->withErrors(['google' => $e->getMessage()]);
        }
        Cache::forget(self::OPTIONS_CACHE);

        // Jeśli jest tylko jedno konto / jedna strona — wybierz od razu.
        $opts = self::options($auth, $c->refresh());
        $c->update(array_filter([
            'merchant_account_id' => count($opts['merchant']) === 1 ? $opts['merchant'][0]['id'] : null,
            'search_console_site' => count($opts['sites']) === 1 ? $opts['sites'][0] : null,
        ]));

        return redirect()->to($back)->with('status', 'Połączono z Google. Sprawdź poniżej wybrane konto Merchant Center i stronę w Search Console.');
    }

    public function saveTargets(Request $request, GoogleAuth $auth): RedirectResponse
    {
        $data = $request->validate([
            'merchant_account_id' => ['nullable', 'string', 'regex:/^\d{1,20}$/'],
            'search_console_site' => ['nullable', 'string', 'max:191'],
        ], ['merchant_account_id.regex' => 'Identyfikator Merchant Center to same cyfry (widać go w prawym górnym rogu Merchant Center).']);
        $c = GoogleConnection::current();
        $merchant = $data['merchant_account_id'] ?? null;
        $c->update([
            'merchant_account_id' => $merchant,
            'search_console_site' => $data['search_console_site'] ?? null,
        ]);

        if ($merchant && $c->isConnected()) {
            try {
                $auth->registerMerchant($c, $merchant);
                Cache::forget(self::OPTIONS_CACHE);
            } catch (Throwable $e) {
                return redirect()->to(route('trends.index').'#google')->withErrors(['google' => $e->getMessage()]);
            }
        }

        return redirect()->to(route('trends.index').'#google')->with('status', 'Zapisano. Dane z Google pojawią się w najbliższym raporcie (możesz kliknąć „Odśwież raport teraz”).');
    }

    public function disconnect(GoogleAuth $auth): RedirectResponse
    {
        $auth->disconnect(GoogleConnection::current());
        Cache::forget(self::OPTIONS_CACHE);

        return redirect()->to(route('trends.index').'#google')->with('status', 'Odłączono konto Google.');
    }

    /**
     * Konta Merchant Center i strony Search Console dostępne po zalogowaniu (pamiętane 10 min).
     *
     * @return array{merchant: array<int, array{id: string, name: string}>, sites: array<int, string>, errors: array<int, string>}
     */
    public static function options(GoogleAuth $auth, GoogleConnection $c): array
    {
        if (! $c->isConnected()) {
            return ['merchant' => [], 'sites' => [], 'errors' => []];
        }

        return Cache::remember(self::OPTIONS_CACHE, 600, function () use ($auth, $c) {
            $out = ['merchant' => [], 'sites' => [], 'errors' => []];
            try {
                $out['merchant'] = $auth->merchantAccounts($c);
            } catch (Throwable $e) {
                $out['errors'][] = $e->getMessage();
            }
            try {
                $out['sites'] = $auth->searchConsoleSites($c);
            } catch (Throwable $e) {
                $out['errors'][] = $e->getMessage();
            }

            return $out;
        });
    }
}
