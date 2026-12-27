<?php

namespace App\Services\Allegro;

use App\Models\AllegroOffer;
use App\Models\AllegroSetting;
use Throwable;

/** Jeden przebieg pracy w tle: zlecenia z panelu, zamówienia, stany i ceny. */
class AllegroRunner
{
    public const EVERY_MINUTES = 15;

    public function __construct(private readonly AllegroOfferService $offers, private readonly AllegroOrderService $orders) {}

    public static function hasWork(): bool
    {
        $s = AllegroSetting::current();

        return $s->isConnected() && ($s->requested_at !== null || self::isDue($s)
            || AllegroOffer::whereIn('status', ['matching', 'queued'])->exists());
    }

    private static function isDue(AllegroSetting $s): bool
    {
        return ($s->sync_enabled || $s->orders_enabled || $s->auto_enabled)
            && ($s->last_run_at === null || $s->last_run_at->lte(now()->subMinutes(self::EVERY_MINUTES)));
    }

    public function run(bool $force = false): string
    {
        $s = AllegroSetting::current();
        if (! $s->isConnected()) {
            return 'Konto Allegro nie jest połączone.';
        }
        $requested = $force || $s->requested_at !== null;
        $full = $requested || self::isDue($s);
        $s->update(['requested_at' => null] + ($full ? ['last_run_at' => now()] : []));

        $msg = [];
        try {
            // Najpierw zamówienia: pomniejszają stan w sklepie, zanim porównamy go z Allegro.
            if ($full && $s->orders_enabled) {
                $o = $this->orders->sync();
                $msg[] = "Zamówienia: nowe {$o['created']}, anulowane {$o['cancelled']}, błędy {$o['errors']}.";
            }
        } catch (Throwable $e) {
            $msg[] = 'Zamówienia — błąd: '.$e->getMessage();
        }

        // Dopasowanie z pomocą AI trwa po kilkanaście sekund, więc robimy je partiami; reszta w następnej minucie.
        foreach (AllegroOffer::where('status', 'matching')->limit(10)->get() as $offer) {
            $this->offers->match($offer);
        }
        try {
            if ($s->auto_enabled && ($n = $this->offers->queueReady()) > 0) {
                $msg[] = "Automat wystawia: {$n}.";
            }
        } catch (Throwable $e) {
            $msg[] = 'Automatyczne wystawianie, błąd: '.$e->getMessage();
        }
        foreach (AllegroOffer::where('status', 'queued')->limit(20)->get() as $offer) {
            $this->offers->processQueued($offer);
        }

        try {
            if ($full && ($requested || $s->sync_enabled)) {
                $r = $this->offers->sync();
                $msg[] = "Oferty: {$r['offers']}, zmienione ceny {$r['price']}, stany {$r['stock']}, zakończone z braku towaru {$r['ended']}, wznowione {$r['resumed']}, błędy {$r['errors']}.";
            }
        } catch (Throwable $e) {
            $msg[] = 'Stany i ceny — błąd: '.$e->getMessage();
        }

        if ($full) {
            AllegroSetting::current()->update(['last_run_message' => mb_substr(implode("\n", $msg), 0, 2000)]);
        }

        return $msg === [] ? 'Wykonano zlecenia z panelu.' : implode("\n", $msg);
    }
}
