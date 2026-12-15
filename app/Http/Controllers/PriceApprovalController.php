<?php

namespace App\Http\Controllers;

use App\Models\PriceApproval;
use App\Models\SyncRun;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class PriceApprovalController extends Controller
{
    public function index(Request $request): View
    {
        // Raport zmian cen z ostatniej synchronizacji (informacyjny).
        // Filtry: kierunek (wzrost/spadek/wszystko), min. % zmiany, sortowanie.
        $direction = $request->query('direction', 'all'); // all | up | down
        $minChange = (float) $request->query('min', 0);
        $sort = $request->query('sort', 'change_desc'); // change_desc | change_asc | price_desc | price_asc

        $query = PriceApproval::query()
            ->whereIn('status', ['reported', 'seen']);

        if ($direction === 'up') {
            $query->where('change_percent', '>', 0);
        } elseif ($direction === 'down') {
            $query->where('change_percent', '<', 0);
        }

        if ($minChange > 0) {
            $query->whereRaw('ABS(change_percent) >= ?', [$minChange]);
        }

        match ($sort) {
            'change_asc' => $query->orderByRaw('ABS(change_percent) ASC'),
            'price_desc' => $query->orderBy('new_price', 'desc'),
            'price_asc' => $query->orderBy('new_price', 'asc'),
            default => $query->orderByRaw('ABS(change_percent) DESC'),
        };

        $changes = $query->paginate(50)->withQueryString();

        // Statystyki nagłówkowe
        $stats = [
            'total' => PriceApproval::whereIn('status', ['reported', 'seen'])->count(),
            'up' => PriceApproval::whereIn('status', ['reported', 'seen'])->where('change_percent', '>', 0)->count(),
            'down' => PriceApproval::whereIn('status', ['reported', 'seen'])->where('change_percent', '<', 0)->count(),
            'biggest_drop' => PriceApproval::whereIn('status', ['reported', 'seen'])->min('change_percent'),
            'biggest_rise' => PriceApproval::whereIn('status', ['reported', 'seen'])->max('change_percent'),
        ];

        return view('prices.index', compact('changes', 'stats', 'direction', 'minChange', 'sort'));
    }

    public function clear(): RedirectResponse
    {
        PriceApproval::whereIn('status', ['reported', 'seen'])->delete();

        return back()->with('status', 'Raport zmian cen wyczyszczony.');
    }
}
