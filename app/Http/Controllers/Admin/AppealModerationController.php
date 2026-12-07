<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Report;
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
        $result = DB::transaction(function () use ($request, $appeal, $scores) {
            $lockedAppeal = ReportAppeal::whereKey($appeal->id)->lockForUpdate()->firstOrFail();

            if ($lockedAppeal->status !== 'pending') {
                return ['outcome' => 'already_reviewed'];
            }

            $report = Report::withTrashed()->with('venue')->lockForUpdate()->find($lockedAppeal->report_id);
            if (! $report || $report->trashed()) {
                return ['outcome' => 'missing_report'];
            }

            $lockedAppeal->update([
                'status' => 'approved',
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);

            $report->update([
                'status' => 'verified',
                'verified_by' => $request->user()->id,
                'verified_at' => now(),
                'needs_review' => false,
            ]);

            $lockedAppeal->user?->recalcTrust();
            if ($report->venue) {
                $scores->recalcVenue($report->venue);
            }

            AuditLog::record($request->user()->id, 'report_appeal.approved', [
                'appeal_id' => $lockedAppeal->id,
                'report_id' => $report->id,
            ]);

            return ['outcome' => 'approved'];
        }, 3);

        if ($result['outcome'] === 'already_reviewed') {
            return back()->with('error', __('This appeal has already been reviewed.'));
        }

        if ($result['outcome'] === 'missing_report') {
            return back()->with('error', __('Cannot approve appeal because the underlying report was removed.'));
        }

        return back()->with('status', __('Appeal approved.'));
    }

    public function reject(Request $request, ReportAppeal $appeal): RedirectResponse
    {
        $outcome = DB::transaction(function () use ($request, $appeal) {
            $lockedAppeal = ReportAppeal::whereKey($appeal->id)->lockForUpdate()->firstOrFail();

            if ($lockedAppeal->status !== 'pending') {
                return 'already_reviewed';
            }

            $lockedAppeal->update([
                'status' => 'rejected',
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);

            AuditLog::record($request->user()->id, 'report_appeal.rejected', [
                'appeal_id' => $lockedAppeal->id,
                'report_id' => $lockedAppeal->report_id,
            ]);

            return 'rejected';
        }, 3);

        if ($outcome === 'already_reviewed') {
            return back()->with('error', __('This appeal has already been reviewed.'));
        }

        return back()->with('status', __('Appeal rejected.'));
    }
}
