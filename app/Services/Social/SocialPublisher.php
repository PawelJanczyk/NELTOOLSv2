<?php

namespace App\Services\Social;

use App\Models\SocialPost;
use App\Models\SocialSetting;
use Illuminate\Support\Collection;
use RuntimeException;
use Throwable;

/**
 * Publikuje ZATWIERDZONE posty na Facebooku i Instagramie.
 * Każda platforma osobno: jeśli Facebook poszedł, a Instagram nie — ponowna próba nie zdubluje posta na Facebooku.
 */
class SocialPublisher
{
    public function __construct(private readonly MetaClient $meta) {}

    /** Posty, których godzina właśnie nadeszła (okno 2 godzin — starsze nie wyjdą z opóźnieniem). */
    public function due(): Collection
    {
        return SocialPost::where('status', 'approved')
            ->where('scheduled_for', '<=', now())
            ->where('scheduled_for', '>=', now()->subHours(2))
            ->orderBy('scheduled_for')->get();
    }

    public static function canPublish(SocialSetting $s): bool
    {
        return $s->metaConnected() && (string) $s->public_base_url !== '' && ($s->publish_facebook || $s->publish_instagram);
    }

    public function publish(SocialPost $post, int $igWaitSeconds = 3): SocialPost
    {
        $s = SocialSetting::current();
        if (! self::canPublish($s)) {
            throw new RuntimeException('Brak połączenia z Facebookiem/Instagramem — podłącz konto w zakładce Social.');
        }
        if (! in_array($post->status, ['approved', 'failed'], true)) {
            throw new RuntimeException('Publikować można tylko zatwierdzone posty.');
        }
        $image = (string) $post->imageUrl();
        $errors = [];

        if ($s->publish_facebook && ! $post->facebook_post_id) {
            try {
                $post->facebook_post_id = $this->meta->publishFacebookPhoto($s->meta_page_id, $s->meta_page_token, $image, $post->facebookText($s));
                $post->save();
            } catch (Throwable $e) {
                $errors[] = 'Facebook: '.$e->getMessage();
            }
        }

        if ($s->publish_instagram && ! $post->instagram_media_id) {
            if (! $s->ig_user_id) {
                $errors[] = 'Instagram: strona nie ma połączonego konta firmowego Instagram.';
            } else {
                try {
                    $post->instagram_media_id = $this->meta->publishInstagramPhoto($s->ig_user_id, $s->meta_page_token, $image, $post->instagramText($s), $igWaitSeconds);
                    $post->save();
                } catch (Throwable $e) {
                    $errors[] = 'Instagram: '.$e->getMessage();
                }
            }
        }

        $post->fill($errors === []
            ? ['status' => 'published', 'published_at' => now(), 'error_message' => null]
            : ['status' => 'failed', 'error_message' => mb_substr(implode("\n", $errors), 0, 2000)]);
        if ($errors !== [] && ($post->facebook_post_id || $post->instagram_media_id) && $post->published_at === null) {
            $post->published_at = now(); // częściowo opublikowany
        }
        $post->save();

        return $post;
    }
}
