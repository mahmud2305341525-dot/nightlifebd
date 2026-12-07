<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\RunLiveDataSyncJob;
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

        if (config('nightlife.use_queue')) {
            RunLiveDataSyncJob::dispatch($target, $request->user()->id);

            AuditLog::record($request->user()->id, 'admin.live_data_sync_queued', [
                'target' => $target,
            ]);

            return back()->with('status', __('Live data sync queued for :target.', ['target' => $target]));
        }

        $exitCode = RunLiveDataSyncJob::runArtisanTarget($target);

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
