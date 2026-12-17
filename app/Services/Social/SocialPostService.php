<?php

namespace App\Services\Social;

use App\Models\SocialPost;
use App\Models\SocialSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Przygotowuje posty na dany dzień: wybór produktu → treść (AI) → grafika.
 * Etap 1: nic nie jest publikowane — posty czekają w zakładce „Social”.
 */
class SocialPostService
{
    public const TZ = 'Europe/Warsaw';

    public function __construct(
        private readonly SocialProductPicker $picker,
        private readonly SocialCaptionWriter $writer,
        private readonly SocialImageRenderer $renderer,
    ) {}

    public static function isPrepareDue(SocialSetting $s, ?\DateTimeInterface $now = null): bool
    {
        $now = $now ? Carbon::instance($now) : now();

        return $s->enabled && $now->copy()->setTimezone(self::TZ)->format('H:i') === $s->prepare_time;
    }

    /**
     * Uzupełnia posty na dziś (czas polski) do liczby godzin z ustawień.
     * Godziny, które już minęły, są pomijane — chyba że $includePast (np. podgląd z przycisku wieczorem).
     *
     * @return array{created: int, errors: array<int, string>}
     */
    public function prepareDay(?Carbon $day = null, bool $includePast = false, ?callable $log = null): array
    {
        $log ??= fn (string $m) => null;
        $s = SocialSetting::current();
        $now = now()->setTimezone(self::TZ);
        $day = ($day ?? $now)->copy()->setTimezone(self::TZ)->startOfDay();

        $this->expireOld();

        $existing = SocialPost::whereDate('post_date', $day->toDateString())
            ->whereNotIn('status', ['replaced', 'skipped'])->get();
        $takenSlots = $existing->map(fn ($p) => $p->scheduled_for?->setTimezone(self::TZ)->format('H:i'))->filter()->all();
        $ids = $existing->pluck('shopify_product_id')->all();
        $types = $existing->pluck('product_type')->filter()->all();

        $created = 0;
        $errors = [];
        foreach ($s->times() as $time) {
            if (in_array($time, $takenSlots, true)) {
                continue;
            }
            $at = Carbon::parse($day->toDateString().' '.$time, self::TZ);
            if (! $includePast && $at->lte($now)) {
                continue;
            }
            try {
                $log("Godzina {$time}: wybieram produkt…");
                $post = $this->createPost($s, $day, $at, $ids, $types);
                if ($post === null) {
                    $errors[] = 'Brak kolejnych produktów spełniających warunki (aktywne, ze zdjęciem, stan > '.($s->min_stock - 1).').';
                    break;
                }
                $ids[] = $post->shopify_product_id;
                $types[] = $post->product_type;
                $created++;
                $log("  → {$post->title}");
            } catch (Throwable $e) {
                $errors[] = "{$time}: ".$e->getMessage();
                $log('  błąd: '.$e->getMessage());
            }
        }

        // Posty przygotowane wcześniej w starym wyglądzie (bez ramki) — nowa grafika
        foreach ($existing as $post) {
            if ($post->frame === null && $this->canRerender($post)) {
                try {
                    $this->rerender($post);
                    $log("Nowa grafika: {$post->title}");
                } catch (Throwable $e) {
                    $errors[] = "Grafika „{$post->title}”: ".$e->getMessage();
                }
            }
        }

        $s->update([
            'last_prepared_at' => now(),
            'prepare_requested_at' => null,
            'last_error' => $errors === [] ? null : mb_substr(implode("\n", $errors), 0, 2000),
        ]);

        return ['created' => $created, 'errors' => $errors];
    }

    /** Zamienia produkt w poście na inny (ta sama godzina). */
    public function replace(SocialPost $old): SocialPost
    {
        if (! in_array($old->status, ['pending', 'approved', 'failed'], true)) {
            throw new RuntimeException('Tego posta nie można już zamienić.');
        }
        $s = SocialSetting::current();
        $sameDay = SocialPost::whereDate('post_date', $old->post_date->toDateString())
            ->whereNotIn('status', ['skipped'])->get();
        $new = $this->createPost(
            $s,
            Carbon::parse($old->post_date->toDateString(), self::TZ),
            $old->scheduled_for?->copy() ?? now(),
            $sameDay->pluck('shopify_product_id')->all(),
            $sameDay->pluck('product_type')->filter()->all(),
        );
        if ($new === null) {
            throw new RuntimeException('Nie znalazłem innego produktu spełniającego warunki.');
        }
        $old->update(['status' => 'replaced']);
        $this->deleteImage($old);

        return $new;
    }

    /** Odświeża tylko treść (np. gdy opis się nie podoba) — ten sam produkt. */
    public function rewrite(SocialPost $post): void
    {
        $s = SocialSetting::current();
        $res = $this->writer->write($this->productArray($post), $s);
        $post->update(['caption' => $res['caption'], 'cost_pln' => $post->cost_pln + $res['cost_pln']]);
    }

    /** Posty z minionych godzin (niezatwierdzone albo nieopublikowane) nie wyjdą z opóźnieniem. */
    public function expireOld(): int
    {
        return SocialPost::whereIn('status', ['pending', 'approved'])->where('scheduled_for', '<', now()->subHours(2))
            ->whereNull('facebook_post_id')->whereNull('instagram_media_id')
            ->update(['status' => 'expired']);
    }

    /**
     * @param array<int, string> $excludeIds
     * @param array<int, string> $excludeTypes
     */
    private function createPost(SocialSetting $s, Carbon $day, Carbon $at, array $excludeIds, array $excludeTypes): ?SocialPost
    {
        $p = $this->picker->pick($s, $excludeIds, $excludeTypes);
        if ($p === null) {
            return null;
        }
        $caption = $this->writer->write($p, $s);
        $token = Str::random(40);
        $recentFrames = SocialPost::whereNotNull('frame')->latest('id')->limit(3)->pluck('frame')->all();
        $frame = $this->renderer->render($p, storage_path('app/social/'.$token.'.jpg'), (int) $s->free_shipping_from, null, $recentFrames);

        return SocialPost::create([
            'post_date' => $day->toDateString(),
            'scheduled_for' => $at->copy()->utc(),
            'status' => $s->require_approval ? 'pending' : 'approved',
            'approved_at' => $s->require_approval ? null : now(),
            'shopify_product_id' => $p['id'],
            'handle' => $p['handle'],
            'title' => mb_substr($p['title'], 0, 500),
            'product_type' => mb_substr((string) $p['type_key'], 0, 255) ?: null,
            'product_description' => mb_substr((string) $p['description'], 0, 1000) ?: null,
            'supplier' => $p['supplier'],
            'price' => $p['price'],
            'compare_at_price' => $p['compare_at'],
            'stock' => $p['stock'],
            'markup_percent' => $p['markup'],
            'score' => $p['score'],
            'reason' => mb_substr((string) $p['reason'], 0, 500),
            'source_image_url' => mb_substr((string) $p['image'], 0, 1000),
            'image_token' => $token,
            'frame' => $frame !== '' ? $frame : null,
            'caption' => $caption['caption'],
            'hashtags' => $s->hashtags,
            'cost_pln' => $caption['cost_pln'],
        ]);
    }

    public function canRerender(SocialPost $post): bool
    {
        return in_array($post->status, ['pending', 'approved', 'failed'], true)
            && ! $post->facebook_post_id && ! $post->instagram_media_id;
    }

    /** Nowa grafika (inna ramka) dla tego samego produktu. Nowy adres obrazka, żeby przeglądarka nie pokazała starego. */
    public function rerender(SocialPost $post): void
    {
        $s = SocialSetting::current();
        $token = Str::random(40);
        $avoid = array_values(array_filter(array_merge(
            [$post->frame],
            SocialPost::whereNotNull('frame')->where('id', '!=', $post->id)->latest('id')->limit(3)->pluck('frame')->all(),
        )));
        $frame = $this->renderer->render($this->productArray($post), storage_path('app/social/'.$token.'.jpg'), (int) $s->free_shipping_from, null, $avoid);
        $this->deleteImage($post);
        $post->update(['image_token' => $token, 'frame' => $frame !== '' ? $frame : null]);
    }

    /** @return array<string, mixed> */
    private function productArray(SocialPost $post): array
    {
        return [
            'id' => $post->shopify_product_id, 'title' => $post->title, 'type' => $post->product_type,
            'description' => (string) $post->product_description, 'price' => $post->price, 'compare_at' => $post->compare_at_price,
            'image' => $post->source_image_url,
        ];
    }

    private function deleteImage(SocialPost $post): void
    {
        $path = $post->imagePath();
        if ($path && is_file($path)) {
            @unlink($path);
        }
    }
}
