<?php

namespace App\Services\Social;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Minimalny klient Meta Graph API: strona na Facebooku + konto firmowe Instagram.
 * Tokeny nigdy nie trafiają do logów ani komunikatów błędów.
 */
class MetaClient
{
    public function base(): string
    {
        return 'https://graph.facebook.com/'.config('neltools.meta.graph_version', 'v24.0');
    }

    /**
     * Strony dostępne dla tokenu (z podpiętym Instagramem, jeśli jest).
     *
     * @return array<int, array{id: string, name: string, token: string, ig_id: ?string, ig_username: ?string}>
     */
    public function pages(string $token): array
    {
        $data = $this->get('/me/accounts', $token, [
            'fields' => 'id,name,access_token,instagram_business_account{id,username}',
            'limit' => 100,
        ]);
        $out = [];
        foreach ($data['data'] ?? [] as $p) {
            $out[] = [
                'id' => (string) $p['id'],
                'name' => (string) ($p['name'] ?? ''),
                'token' => (string) ($p['access_token'] ?? ''),
                'ig_id' => isset($p['instagram_business_account']['id']) ? (string) $p['instagram_business_account']['id'] : null,
                'ig_username' => $p['instagram_business_account']['username'] ?? null,
            ];
        }

        return $out;
    }

    /** Post ze zdjęciem na stronie. @return string id posta */
    public function publishFacebookPhoto(string $pageId, string $pageToken, string $imageUrl, string $message): string
    {
        $res = $this->post("/{$pageId}/photos", $pageToken, ['url' => $imageUrl, 'caption' => $message, 'published' => 'true']);

        return (string) ($res['post_id'] ?? $res['id'] ?? throw new RuntimeException('Facebook nie zwrócił numeru posta.'));
    }

    /** Zdjęcie na Instagramie: kontener → czekanie na przetworzenie → publikacja. @return string id posta */
    public function publishInstagramPhoto(string $igId, string $token, string $imageUrl, string $caption, int $waitSeconds = 3): string
    {
        $container = $this->post("/{$igId}/media", $token, ['image_url' => $imageUrl, 'caption' => $caption]);
        $creation = (string) ($container['id'] ?? throw new RuntimeException('Instagram nie przyjął grafiki.'));

        for ($i = 0; $i < 10; $i++) {
            $st = $this->get("/{$creation}", $token, ['fields' => 'status_code']);
            $code = (string) ($st['status_code'] ?? 'FINISHED');
            if ($code === 'FINISHED') {
                break;
            }
            if (in_array($code, ['ERROR', 'EXPIRED'], true)) {
                throw new RuntimeException("Instagram nie przetworzył grafiki (status {$code}).");
            }
            if ($waitSeconds > 0) {
                sleep($waitSeconds);
            }
        }

        $res = $this->post("/{$igId}/media_publish", $token, ['creation_id' => $creation]);

        return (string) ($res['id'] ?? throw new RuntimeException('Instagram nie zwrócił numeru posta.'));
    }

    /** @return array<string, mixed> */
    private function get(string $path, string $token, array $query = []): array
    {
        return $this->decode(Http::timeout(60)->get($this->base().$path, $query + ['access_token' => $token]));
    }

    /** @return array<string, mixed> */
    private function post(string $path, string $token, array $form): array
    {
        return $this->decode(Http::asForm()->timeout(90)->post($this->base().$path, $form + ['access_token' => $token]));
    }

    /** @return array<string, mixed> */
    private function decode(Response $res): array
    {
        $json = $res->json();
        if ($res->failed() || isset($json['error'])) {
            $err = $json['error'] ?? [];
            $msg = (string) ($err['error_user_msg'] ?? $err['message'] ?? ('HTTP '.$res->status()));
            $code = isset($err['code']) ? ' (kod '.$err['code'].')' : '';
            if (in_array((int) ($err['code'] ?? 0), [190, 102], true)) {
                $msg = 'Token Meta jest nieważny albo wygasł — wygeneruj nowy i wklej w panelu. '.$msg;
            } elseif (in_array((int) ($err['code'] ?? 0), [10, 200, 3], true)) {
                $msg = 'Brak uprawnień — sprawdź, czy token ma pages_manage_posts, instagram_content_publish i dostęp do strony/konta. '.$msg;
            }
            throw new RuntimeException(mb_substr(preg_replace('/access_token=[^&\s]+/', 'access_token=***', $msg) ?? $msg, 0, 400).$code);
        }

        return is_array($json) ? $json : [];
    }
}
