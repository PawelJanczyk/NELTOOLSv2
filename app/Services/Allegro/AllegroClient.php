<?php

namespace App\Services\Allegro;

use App\Models\AllegroSetting;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/** Allegro REST API: logowanie (OAuth) i zapytania. Limity i zasady: developer.allegro.pl */
class AllegroClient
{
    private const MEDIA = 'application/vnd.allegro.public.v1+json';

    public const SCOPES = [
        'allegro:api:profile:read',
        'allegro:api:sale:offers:read',
        'allegro:api:sale:offers:write',
        'allegro:api:sale:settings:read',
        'allegro:api:orders:read',
    ];

    public function redirectUri(): string
    {
        $url = route('allegro.callback');
        $host = (string) parse_url($url, PHP_URL_HOST);

        return in_array($host, ['localhost', '127.0.0.1'], true) ? $url : preg_replace('#^http://#', 'https://', $url);
    }

    public function authUrl(AllegroSetting $s, string $state): string
    {
        return $this->authBase().'/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $s->client_id,
            'redirect_uri' => $this->redirectUri(),
            'scope' => implode(' ', self::SCOPES),
            'prompt' => 'confirm',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function exchangeCode(AllegroSetting $s, string $code): void
    {
        $res = $this->tokenRequest($s, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri(),
        ]);
        if ($res->failed() || ! $res->json('access_token') || ! $res->json('refresh_token')) {
            throw new RuntimeException('Allegro nie wydało dostępu: '.self::error($res));
        }
        $this->storeTokens($s, $res);
        $s->update(['connected_at' => now()]);
        $s->update(['account_login' => (string) ($this->get('/me')['login'] ?? '')]);
    }

    public function disconnect(AllegroSetting $s): void
    {
        $s->update(['access_token' => null, 'refresh_token' => null, 'access_expires_at' => null, 'connected_at' => null,
            'account_login' => null, 'last_error' => null, 'sync_enabled' => false, 'orders_enabled' => false]);
    }

    public function get(string $path, array $query = []): array
    {
        return $this->send(fn (PendingRequest $r) => $r->get($this->apiBase().$path, $query));
    }

    public function post(string $path, array $body): array
    {
        return $this->send(fn (PendingRequest $r) => $r->withBody($this->json($body), self::MEDIA)->post($this->apiBase().$path));
    }

    public function patch(string $path, array $body): array
    {
        return $this->send(fn (PendingRequest $r) => $r->withBody($this->json($body), self::MEDIA)->patch($this->apiBase().$path));
    }

    /** @param callable(PendingRequest): Response $call */
    private function send(callable $call): array
    {
        $res = $call($this->http($this->accessToken()));
        if ($res->status() === 401) {
            $res = $call($this->http($this->accessToken(force: true)));
        }
        if ($res->failed()) {
            throw new AllegroException(self::error($res), $res->status(), (array) $res->json('errors', []));
        }

        return $res->json() ?? [];
    }

    private function http(string $token): PendingRequest
    {
        return Http::withToken($token)->timeout(60)->withHeaders([
            'Accept' => self::MEDIA,
            'Accept-Language' => 'pl-PL',
            'User-Agent' => $this->userAgent(),
        ]);
    }

    private function accessToken(bool $force = false): string
    {
        $s = AllegroSetting::current();
        $old = (string) $s->access_token;
        if (! $force && $this->fresh($s)) {
            return $old;
        }

        // Token odświeżający jest jednorazowy — dwa procesy naraz nie mogą go zużyć.
        return Cache::lock('allegro:token', 60)->block(30, function () use ($old, $force): string {
            $s = AllegroSetting::current();
            if ($this->fresh($s) && (! $force || (string) $s->access_token !== $old)) {
                return (string) $s->access_token;
            }
            if (! $s->isConnected()) {
                throw new RuntimeException('Konto Allegro nie jest połączone.');
            }
            $res = $this->tokenRequest($s, ['grant_type' => 'refresh_token', 'refresh_token' => $s->refresh_token]);
            if ($res->failed() || ! $res->json('access_token')) {
                $revoked = $res->json('error') === 'invalid_grant';
                $msg = $revoked
                    ? 'Allegro cofnęło dostęp (np. po zmianie hasła). Kliknij „Połącz z Allegro” ponownie.'
                    : 'Odświeżenie dostępu do Allegro nie powiodło się: '.self::error($res);
                $s->update(['last_error' => $msg] + ($revoked ? ['refresh_token' => null, 'access_token' => null] : []));
                throw new RuntimeException($msg);
            }
            $this->storeTokens($s, $res);

            return (string) $s->access_token;
        });
    }

    private function fresh(AllegroSetting $s): bool
    {
        return (string) $s->access_token !== '' && $s->access_expires_at?->isFuture();
    }

    private function storeTokens(AllegroSetting $s, Response $res): void
    {
        $s->update([
            'access_token' => $res->json('access_token'),
            'refresh_token' => $res->json('refresh_token') ?: $s->refresh_token,
            'access_expires_at' => now()->addSeconds((int) $res->json('expires_in', 43199) - 300),
            'last_error' => null,
        ]);
    }

    private function tokenRequest(AllegroSetting $s, array $data): Response
    {
        return Http::asForm()->withBasicAuth((string) $s->client_id, (string) $s->client_secret)
            ->withHeaders(['User-Agent' => $this->userAgent()])->timeout(30)->post($this->authBase().'/token', $data);
    }

    private function userAgent(): string
    {
        return config('neltools.allegro.app_name').'/1.0 (+'.preg_replace('#^http://#', 'https://', route('allegro.info')).')';
    }

    private function authBase(): string
    {
        return config('neltools.allegro.sandbox') ? 'https://allegro.pl.allegrosandbox.pl/auth/oauth' : 'https://allegro.pl/auth/oauth';
    }

    private function apiBase(): string
    {
        return config('neltools.allegro.sandbox') ? 'https://api.allegro.pl.allegrosandbox.pl' : 'https://api.allegro.pl';
    }

    private function json(array $body): string
    {
        return json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public static function error(Response $res): string
    {
        $errors = self::messages((array) $res->json('errors', []));

        return $errors !== '' ? $errors
            : 'HTTP '.$res->status().': '.Str::limit((string) ($res->json('error_description') ?? $res->body()), 250);
    }

    /** Komunikaty Allegro dla użytkownika, z nazwą pola. */
    public static function messages(array $errors): string
    {
        return collect($errors)->map(function ($e) {
            $msg = (string) ($e['userMessage'] ?? $e['message'] ?? $e['code'] ?? '');

            return $msg.(empty($e['path']) ? '' : ' ['.$e['path'].']');
        })->filter()->unique()->implode("\n");
    }
}
