<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Venue;
use App\Services\SafetyScoreService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VenueModerationController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->validate([
            'status' => ['nullable', 'in:pending,approved,rejected'],
        ])['status'] ?? 'pending';

        return view('admin.venues', [
            'venues' => Venue::with('owner:id,name')->where('status', $status)->latest()->paginate(20)->withQueryString(),
            'status' => $status,
        ]);
    }

    public function approve(Request $request, Venue $venue, SafetyScoreService $score)
    {
        $venue->update(['status' => 'approved']);
        $score->recalcVenue($venue);
        AuditLog::record($request->user()->id, 'venue.approved', ['venue_id' => $venue->id]);

        return back()->with('status', __('Venue approved.'));
    }

    public function reject(Request $request, Venue $venue)
    {
        $venue->update(['status' => 'rejected']);
        AuditLog::record($request->user()->id, 'venue.rejected', ['venue_id' => $venue->id]);

        return back()->with('status', __('Venue rejected.'));
    }

    public function update(Request $request, Venue $venue)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'], 'status' => ['required', 'in:pending,approved,rejected'],
            'owner_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);
        DB::transaction(function () use ($request, $venue, $data) {
            $venue->update($data);
            AuditLog::record($request->user()->id, 'venue.updated', ['venue_id' => $venue->id, 'changes' => $data]);
        });

        return back()->with('status', __('Venue updated.'));
    }

    public function destroy(Request $request, Venue $venue)
    {
        abort_if($venue->reports()->exists() || $venue->events()->exists(), 422, 'Venue cannot be deleted while it has reports or events.');
        DB::transaction(function () use ($request, $venue) {
            $id = $venue->id;
            $venue->delete();
            AuditLog::record($request->user()->id, 'venue.deleted', ['venue_id' => $id]);
        });

        return back()->with('status', __('Venue deleted.'));
    }
}
