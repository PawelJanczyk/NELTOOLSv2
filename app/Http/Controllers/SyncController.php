<?php

namespace App\Http\Controllers;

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

    public function index(): View
    {
        return view('sync.index');
    }

    /** Uruchom teraz — pobranie z URL. */
    public function runNow(): RedirectResponse
    {
        try {
            $run = $this->service->syncFromUrl();

            return redirect()->route('reports.show', $run)
                ->with('status', $run->dry_run
                    ? 'Synchronizacja (DRY-RUN) zakończona — sprawdź raport.'
                    : 'Synchronizacja zakończona.');
        } catch (Throwable $e) {
            return back()->withErrors(['sync' => 'Błąd synchronizacji: '.$e->getMessage()]);
        }
    }

    /** Ręczny upload pliku CSV. */
    public function upload(Request $request): RedirectResponse
    {
        $request->validate([
            'csv' => ['required', 'file', 'mimes:csv,txt', 'max:51200'], // 50 MB
        ]);

        try {
            $path = $request->file('csv')->getRealPath();
            $name = $request->file('csv')->getClientOriginalName();
            $run = $this->service->syncFromFile($path, $name);

            return redirect()->route('reports.show', $run)
                ->with('status', $run->dry_run
                    ? 'Import (DRY-RUN) zakończony — sprawdź raport.'
                    : 'Import zakończony.');
        } catch (Throwable $e) {
            return back()->withErrors(['csv' => 'Błąd importu: '.$e->getMessage()]);
        }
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
