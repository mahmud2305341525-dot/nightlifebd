<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\TakedownRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class TakedownModerationController extends Controller
{
    public function index(): View
    {
        return view('admin.takedowns', ['requests' => TakedownRequest::with(['report', 'venue'])->latest()->paginate(25)]);
    }

    public function accept(Request $request, TakedownRequest $requestRecord): RedirectResponse
    {
        DB::transaction(function () use ($request, $requestRecord) {
            $requestRecord->update(['status' => 'accepted', 'reviewed_at' => now()]);
            $requestRecord->report?->delete();
            if ($requestRecord->venue) {
                $requestRecord->venue->update(['status' => 'rejected']);
            }
            AuditLog::record($request->user()->id, 'takedown.accepted', ['takedown_id' => $requestRecord->id]);
        });

        return back()->with('status', __('Takedown accepted.'));
    }

    public function reject(Request $request, TakedownRequest $requestRecord): RedirectResponse
    {
        DB::transaction(function () use ($request, $requestRecord) {
            $requestRecord->update(['status' => 'rejected', 'reviewed_at' => now()]);
            AuditLog::record($request->user()->id, 'takedown.rejected', ['takedown_id' => $requestRecord->id]);
        });

        return back()->with('status', __('Takedown rejected.'));
    }
}
