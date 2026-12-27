<?php

namespace App\Services\Seo;

use App\Mail\SeoProposalsMail;
use App\Models\SeoProposal;
use App\Models\SeoSetting;
use App\Services\Social\SocialReminder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Codzienny przebieg: audyt całego sklepu, kilka propozycji od redaktora i e-mail. */
class SeoAgent
{
    public const TZ = 'Europe/Warsaw';

    public function __construct(private readonly SeoAuditor $auditor, private readonly SeoEditor $editor) {}

    public static function isDue(SeoSetting $s): bool
    {
        $now = now()->setTimezone(self::TZ);

        // „Od godziny”, a nie „o godzinie”: pominięta minuta crona nie zabiera całego dnia.
        return $s->enabled && $now->format('H:i') >= $s->run_time && $s->last_auto_date !== $now->toDateString();
    }

    /** @return array<int, string> błędy */
    public function run(bool $manual, ?callable $log = null): array
    {
        $log ??= fn (string $m) => null;
        $s = SeoSetting::current();
        if (! $manual) {
            $s->update(['last_auto_date' => now()->setTimezone(self::TZ)->toDateString()]);
        }
        // Proces przerwany w trakcie zapisu: wróć do stanu, w którym Paweł może zdecydować ponownie.
        SeoProposal::where('status', 'applying')->where('updated_at', '<', Carbon::now()->subMinutes(15))
            ->update(['status' => 'pending', 'error_message' => 'Zapis został przerwany. Zatwierdź ponownie.']);

        $errors = [];
        $created = 0;
        try {
            $this->auditor->run($log);
            if ($s->hasKey()) {
                $r = $this->editor->prepare($log);
                $created = $r['created'];
                $errors = $r['errors'];
            }
        } catch (Throwable $e) {
            $errors[] = 'Audyt przerwany: '.$e->getMessage();
        }
        if ($created > 0 && ! $manual && $s->notify_mail && ($to = SocialReminder::recipient())) {
            try {
                Mail::to($to)->send(new SeoProposalsMail(SeoProposal::where('status', 'pending')->latest('id')->get()));
            } catch (Throwable $e) {
                $errors[] = 'E-mail nie wyszedł: '.$e->getMessage();
            }
        }
        $s->update(['requested_at' => null, 'last_error' => $errors === [] ? null : implode("\n", $errors)]);

        return $errors;
    }
}
