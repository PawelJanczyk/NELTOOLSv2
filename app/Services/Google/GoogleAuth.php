<?php

namespace App\Services\Google;

use App\Models\GoogleConnection;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Logowanie do Google (OAuth) na potrzeby odczytu: Merchant Center (raporty rynku) i Search Console.
 * Tylko odczyt — aplikacja niczego nie zmienia na koncie Google.
 */
class GoogleAuth
{
    public const SCOPES = [
        'https://www.googleapis.com/auth/content',              // Merchant Center (wymagany także do odczytu raportów)
        'https://www.googleapis.com/auth/webmasters.readonly',  // Search Console — tylko odczyt
    ];

    public function redirectUri(): string
    {
        $url = route('google.callback');
        $host = (string) parse_url($url, PHP_URL_HOST);

        // Google przyjmuje tylko https (poza lokalnym komputerem) — serwer za proxy mógłby zgłaszać http.
        return in_array($host, ['localhost', '127.0.0.1'], true) ? $url : preg_replace('#^http://#', 'https://', $url);
    }

    public function authUrl(GoogleConnection $c, string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => $c->client_id,
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => implode(' ', self::SCOPES),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'state' => $state,
        ]);
    }

    public function exchangeCode(GoogleConnection $c, string $code): void
    {
        $res = Http::asForm()->timeout(30)->post('https://oauth2.googleapis.com/token', [
            'code' => $code,
            'client_id' => $c->client_id,
            'client_secret' => $c->client_secret,
            'redirect_uri' => $this->redirectUri(),
            'grant_type' => 'authorization_code',
        ]);
        if ($res->failed() || ! $res->json('access_token')) {
            throw new RuntimeException('Google nie wydał tokenu: '.Str::limit((string) ($res->json('error_description') ?? $res->body()), 200));
        }
        $refresh = $res->json('refresh_token');
        if (! $refresh && ! $c->refresh_token) {
            throw new RuntimeException('Google nie zwrócił stałego dostępu (refresh token). Usuń dostęp aplikacji na myaccount.google.com/permissions i połącz ponownie.');
        }
        $c->update([
            'refresh_token' => $refresh ?: $c->refresh_token,
            'access_token' => $res->json('access_token'),
            'access_expires_at' => now()->addSeconds((int) $res->json('expires_in', 3600) - 60),
            'scopes' => (string) $res->json('scope'),
            'connected_at' => now(),
            'last_error' => null,
        ]);
    }

    public function accessToken(GoogleConnection $c): string
    {
        if (! $c->isConnected()) {
            throw new RuntimeException('Konto Google nie jest połączone.');
        }
        if ($c->access_token && $c->access_expires_at && $c->access_expires_at->isFuture()) {
            return (string) $c->access_token;
        }

        $res = Http::asForm()->timeout(30)->post('https://oauth2.googleapis.com/token', [
            'client_id' => $c->client_id,
            'client_secret' => $c->client_secret,
            'refresh_token' => $c->refresh_token,
            'grant_type' => 'refresh_token',
        ]);
        if ($res->failed() || ! $res->json('access_token')) {
            $err = (string) ($res->json('error') ?? '');
            $msg = $err === 'invalid_grant'
                ? 'Google cofnął dostęp (np. aplikacja w trybie testowym — dostęp wygasa po 7 dniach). Kliknij „Połącz z Google” ponownie.'
                : 'Odświeżenie dostępu Google nie powiodło się: '.Str::limit($res->body(), 200);
            $c->update(['last_error' => $msg]);
            throw new RuntimeException($msg);
        }
        $c->update([
            'access_token' => $res->json('access_token'),
            'access_expires_at' => now()->addSeconds((int) $res->json('expires_in', 3600) - 60),
            'last_error' => null,
        ]);

        return (string) $res->json('access_token');
    }

    public function http(GoogleConnection $c): PendingRequest
    {
        return Http::withToken($this->accessToken($c))->acceptJson()->timeout(60);
    }

    public function disconnect(GoogleConnection $c): void
    {
        if ($c->refresh_token) {
            Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/revoke', ['token' => $c->refresh_token]);
        }
        $c->update(['refresh_token' => null, 'access_token' => null, 'access_expires_at' => null, 'connected_at' => null,
            'merchant_account_id' => null, 'search_console_site' => null, 'scopes' => null]);
    }

    /** @return array<int, array{id: string, name: string}> */
    public function merchantAccounts(GoogleConnection $c): array
    {
        $res = $this->http($c)->get('https://merchantapi.googleapis.com/accounts/v1/accounts', ['pageSize' => 100]);
        if ($res->failed()) {
            throw new RuntimeException('Merchant Center: '.self::error($res));
        }

        return collect($res->json('accounts', []))
            ->map(fn ($a) => ['id' => (string) ($a['accountId'] ?? Str::afterLast((string) ($a['name'] ?? ''), '/')),
                'name' => (string) ($a['accountName'] ?? $a['name'] ?? '')])
            ->filter(fn ($a) => $a['id'] !== '')->values()->all();
    }

    /**
     * Merchant API wymaga jednorazowego „zarejestrowania” projektu Google Cloud na koncie Merchant Center
     * (wymaga uprawnień administratora konta). Jeśli już zarejestrowany — nic nie robi.
     */
    public function registerMerchant(GoogleConnection $c, string $accountId): void
    {
        $base = "https://merchantapi.googleapis.com/accounts/v1/accounts/{$accountId}/developerRegistration";
        $check = $this->http($c)->get($base);
        if ($check->successful() && ! empty($check->json('gcpIds'))) {
            return;
        }
        $res = $this->http($c)->post($base.':registerGcp', (object) []);
        if ($res->failed() && $res->status() !== 409) {
            throw new RuntimeException('Rejestracja w Merchant Center: '.self::error($res));
        }
    }

    /** @return array<int, string> */
    public function searchConsoleSites(GoogleConnection $c): array
    {
        $res = $this->http($c)->get('https://www.googleapis.com/webmasters/v3/sites');
        if ($res->failed()) {
            throw new RuntimeException('Search Console: '.self::error($res));
        }

        return collect($res->json('siteEntry', []))
            ->filter(fn ($s) => ($s['permissionLevel'] ?? '') !== 'siteUnverifiedUser')
            ->pluck('siteUrl')->values()->all();
    }

    public static function error(Response $res): string
    {
        $msg = (string) ($res->json('error.message') ?? $res->body());
        if (str_contains($msg, 'has not been used') || str_contains($msg, 'is disabled')) {
            return 'API jest wyłączone w projekcie Google Cloud — włącz je (krok 2 instrukcji). '.Str::limit($msg, 150);
        }

        return 'HTTP '.$res->status().': '.Str::limit($msg, 250);
    }
}
