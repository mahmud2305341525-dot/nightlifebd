<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\PublicCatalogCache;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\Rule;

class LiveDataSyncController extends Controller
{
    public function sync(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'target' => ['required', 'string', Rule::in(['news', 'osm_venues', 'osm_havens', 'transit', 'google_places'])],
        ]);

        $target = $validated['target'];

        $exitCode = match ($target) {
            'news' => Artisan::call('incidents:fetch-news', ['--limit' => 25]),
            'osm_venues' => Artisan::call('venues:import'),
            'osm_havens' => Artisan::call('havens:import'),
            'transit' => Artisan::call('transit:import'),
            'google_places' => Artisan::call('venues:enrich-places', ['--limit' => 15]),
        };

        $output = trim(Artisan::output());
        PublicCatalogCache::forgetAll();

        AuditLog::record($request->user()->id, 'admin.live_data_sync', [
            'target' => $target,
            'exit_code' => $exitCode,
        ]);

        if ($exitCode !== 0) {
            return back()->with('error', $output !== '' ? $output : __('Live data sync failed for :target.', ['target' => $target]));
        }

        return back()->with('status', $output !== '' ? $output : __('Live data sync completed.'));
    }
}
