<?php

namespace App\Services;

use App\Models\SyncRun;
use Illuminate\Support\Facades\Cache;

/**
 * Synchronizacja Songmics zlecana z panelu.
 *
 * Pełna synchronizacja trwa dłużej niż limit czasu żądania przeglądarki (strona się „wieszała”,
 * a raport zostawał na zawsze jako „w toku”). Przycisk tylko zapisuje zlecenie, a wykonuje je
 * serwer: harmonogram (`songmics:sync --zlecone`) sprawdza zlecenia co minutę.
 */
class SongmicsQueue
{
    public const REQUEST_KEY = 'songmics:sync_requested';

    /** Po tylu godzinach raport „w toku” uznajemy za przerwany (pełny przebieg trwa zwykle kilka–kilkanaście minut). */
    public const STALE_HOURS = 3;

    /** @param array{file?: ?string, name?: ?string} $source */
    public function request(array $source = []): void
    {
        Cache::forever(self::REQUEST_KEY, [
            'file' => $source['file'] ?? null,
            'name' => $source['name'] ?? null,
            'at' => time(),
        ]);
    }

    /** @return array{file: ?string, name: ?string, at: int}|null */
    public function pending(): ?array
    {
        $r = Cache::get(self::REQUEST_KEY);

        return is_array($r) ? $r : null;
    }

    /** Zabiera zlecenie (tylko jeden proces je dostanie). */
    public function take(): ?array
    {
        $lock = Cache::lock('songmics:sync_take', 30);
        if (! $lock->get()) {
            return null;
        }
        try {
            $r = $this->pending();
            Cache::forget(self::REQUEST_KEY);

            return $r;
        } finally {
            $lock->release();
        }
    }

    public function running(): ?SyncRun
    {
        $this->failStale();

        return SyncRun::where('status', 'running')->latest('id')->first();
    }

    /** Raporty, które utknęły jako „w toku” (np. przerwane przez limit czasu przeglądarki) → oznacz jako przerwane. */
    public function failStale(): int
    {
        return SyncRun::where('status', 'running')
            ->where('created_at', '<', now()->subHours(self::STALE_HOURS))
            ->update([
                'status' => 'failed',
                'error_message' => 'Przerwana — przebieg nie zakończył się (najpewniej limit czasu serwera). Uruchom ponownie.',
                'finished_at' => now(),
            ]);
    }
}
