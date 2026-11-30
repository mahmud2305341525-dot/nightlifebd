<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ReportAppeal;
use App\Services\SafetyScoreService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AppealModerationController extends Controller
{
    public function index(): View
    {
        return view('admin.appeals', ['appeals' => ReportAppeal::with(['report', 'user'])->latest()->paginate(25)]);
    }

    public function approve(Request $request, ReportAppeal $appeal, SafetyScoreService $scores): RedirectResponse
    {
        DB::transaction(function () use ($request, $appeal, $scores) {
            $appeal->update(['status' => 'approved', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
            $appeal->report->update(['status' => 'verified', 'verified_at' => now(), 'moderated_by' => $request->user()->id]);
            $appeal->user->recalcTrust();
            if ($appeal->report->venue) {
                $scores->recalcVenue($appeal->report->venue);
            }
            AuditLog::record($request->user()->id, 'report_appeal.approved', ['appeal_id' => $appeal->id, 'report_id' => $appeal->report_id]);
        });

        return back()->with('status', __('Appeal approved.'));
    }

    public function reject(Request $request, ReportAppeal $appeal): RedirectResponse
    {
        DB::transaction(function () use ($request, $appeal) {
            $appeal->update(['status' => 'rejected', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
            AuditLog::record($request->user()->id, 'report_appeal.rejected', ['appeal_id' => $appeal->id, 'report_id' => $appeal->report_id]);
        });

        return back()->with('status', __('Appeal rejected.'));
    }
}
