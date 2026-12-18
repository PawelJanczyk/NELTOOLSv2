<?php

namespace App\Services\Social;

use App\Mail\SocialReminderMail;
use App\Models\MailSetting;
use App\Models\SocialPost;
use App\Models\SocialSetting;
use App\Services\Mail\PanelMailer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Przypomnienia e-mailem o postach czekających na „Zatwierdź”:
 * rano po przygotowaniu postów (lista na dziś) i X minut przed godziną posta, jeśli nadal nie jest zatwierdzony.
 * Adres = Ustawienia → Poczta → „Raporty wysyłaj na adres”.
 */
class SocialReminder
{
    public static function recipient(): ?string
    {
        try {
            $m = MailSetting::find(1);

            return $m && $m->notify_email && PanelMailer::configured() ? (string) $m->notify_email : null;
        } catch (Throwable) {
            return null;
        }
    }

    public static function active(SocialSetting $s): bool
    {
        return $s->enabled && $s->require_approval && $s->reminder_mail && self::recipient() !== null;
    }

    /** Rano: wszystkie dzisiejsze posty czekające na akceptację (jeszcze przed swoją godziną). */
    public function morning(): int
    {
        $s = SocialSetting::current();
        if (! self::active($s)) {
            return 0;
        }
        $posts = SocialPost::where('status', 'pending')->where('scheduled_for', '>', now())
            ->whereDate('post_date', now()->setTimezone(SocialPostService::TZ)->toDateString())
            ->orderBy('scheduled_for')->get();

        return $this->send($posts, 'morning') ? $posts->count() : 0;
    }

    /** Posty, których godzina zbliża się (≤ X minut), nadal niezatwierdzone i bez przypomnienia. */
    public function dueSoon(SocialSetting $s): Collection
    {
        $minutes = max(5, (int) ($s->reminder_minutes ?: 60));

        return SocialPost::where('status', 'pending')->whereNull('reminded_at')
            ->where('scheduled_for', '>', now())
            ->where('scheduled_for', '<=', now()->addMinutes($minutes))
            ->orderBy('scheduled_for')->get();
    }

    public function soon(): int
    {
        $s = SocialSetting::current();
        if (! self::active($s)) {
            return 0;
        }
        $posts = $this->dueSoon($s);

        return $this->send($posts, 'soon') ? $posts->count() : 0;
    }

    private function send(Collection $posts, string $kind): bool
    {
        if ($posts->isEmpty() || ! ($to = self::recipient())) {
            return false;
        }
        try {
            Mail::to($to)->send(new SocialReminderMail($posts, $kind));
            if ($kind === 'soon') {
                SocialPost::whereIn('id', $posts->pluck('id'))->update(['reminded_at' => now()]);
            }

            return true;
        } catch (Throwable $e) {
            Log::warning('Social: przypomnienie e-mail nie wyszło: '.$e->getMessage());

            return false;
        }
    }
}
