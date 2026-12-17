<?php

namespace App\Http\Controllers;

use App\Models\SyncRun;
use App\Services\DropXl\DropXlCatalogService;
use App\Services\SongmicsQueue;
use App\Services\SongmicsSyncService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

class SyncController extends Controller
{
    public function __construct(private readonly SongmicsSyncService $service)
    {
    }

    public function index(SongmicsQueue $queue): View
    {
        $running = $queue->running();

        return view('sync.index', [
            'pending' => $queue->pending(),
            'running' => $running,
            'lastRun' => SyncRun::latest('id')->first(),
        ]);
    }

    /**
     * Uruchom teraz — tylko zlecenie. Synchronizację wykonuje serwer w tle (w ciągu minuty),
     * bo pełny przebieg trwa dłużej niż limit czasu strony.
     */
    public function runNow(SongmicsQueue $queue, DropXlCatalogService $launcher): RedirectResponse
    {
        if ($queue->running() !== null) {
            return redirect()->route('sync.index')->with('status', 'Synchronizacja Songmics już trwa — postęp widać poniżej.');
        }
        $queue->request();
        $launcher->launchInBackground('songmics:sync --zlecone', 'songmics-sync.log');

        return redirect()->route('sync.index')->with('status', 'Synchronizacja zlecona — ruszy na serwerze w ciągu minuty. Możesz zamknąć stronę, raport pojawi się w zakładce „Raporty”.');
    }

    /** Ręczny upload pliku CSV — plik zapisujemy, a synchronizację wykonuje serwer w tle. */
    public function upload(Request $request, SongmicsQueue $queue, DropXlCatalogService $launcher): RedirectResponse
    {
        $request->validate([
            'csv' => ['required', 'file', 'mimes:csv,txt', 'max:51200'], // 50 MB
        ]);
        if ($queue->running() !== null) {
            return back()->withErrors(['csv' => 'Synchronizacja Songmics właśnie trwa — wgraj plik, gdy się skończy.']);
        }

        $dir = storage_path('app/songmics-upload');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $name = $request->file('csv')->getClientOriginalName();
        $file = $request->file('csv')->move($dir, now()->format('Ymd-His').'-'.bin2hex(random_bytes(4)).'.csv');
        $queue->request(['file' => $file->getPathname(), 'name' => $name]);
        $launcher->launchInBackground('songmics:sync --zlecone', 'songmics-sync.log');

        return redirect()->route('sync.index')->with('status', 'Plik „'.$name.'” przyjęty — synchronizacja ruszy na serwerze w ciągu minuty.');
    }

    /** Test pobrania pliku bez synchronizacji. */
    public function testDownload(): RedirectResponse
    {
        try {
            $result = $this->service->testDownload();

            return back()->with('status', sprintf(
                'Test OK: pobrano %s MB, %d produktów, %d ostrzeżeń.',
                number_format($result['size_bytes'] / 1024 / 1024, 1),
                $result['products'],
                $result['warnings'],
            ));
        } catch (Throwable $e) {
            return back()->withErrors(['sync' => 'Test nieudany: '.$e->getMessage()]);
        }
    }
}
