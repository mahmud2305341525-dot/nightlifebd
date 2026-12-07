<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ReportFlag;
use App\Services\SafetyScoreService;
use App\Services\StaffAuthorizationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ReportFlagModerationController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->input('status', 'pending');
        $flags = ReportFlag::with(['report.user', 'report.venue', 'user', 'reviewer'])
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->latest()
            ->paginate(20);

        return view('admin.flags.index', compact('flags', 'status'));
    }

    public function dismiss(Request $request, ReportFlag $flag)
    {
        $flag->update([
            'status' => 'dismissed',
            'reviewed_by' => $request->user()->id,
            'action_taken' => 'dismissed',
        ]);

        AuditLog::record($request->user()->id, 'report_flag.dismissed', [
            'flag_id' => $flag->id,
            'report_id' => $flag->report_id,
        ]);

        return back()->with('status', __('Report flag was dismissed.'));
    }

    public function resolve(Request $request, ReportFlag $flag, SafetyScoreService $scores, StaffAuthorizationService $staffAuth)
    {
        $validated = $request->validate([
            'action' => ['nullable', Rule::in(['reject_report', 'ban_author'])],
        ]);
        $action = $validated['action'] ?? 'reject_report';
        $report = $flag->report()->withTrashed()->with(['user', 'venue'])->first();

        if (! $report) {
            $actionText = 'Closed flag because the underlying report no longer exists';
            DB::transaction(function () use ($request, $flag, $action, $actionText) {
                $flag->update([
                    'status' => 'resolved',
                    'reviewed_by' => $request->user()->id,
                    'action_taken' => $actionText,
                ]);
                AuditLog::record($request->user()->id, 'report_flag.resolved', [
                    'flag_id' => $flag->id,
                    'report_id' => $flag->report_id,
                    'action' => $action,
                    'missing_report' => true,
                ]);
            }, 3);

            return back()->with('status', __('Report flag resolved: :action.', ['action' => $actionText]));
        }

        if ($action === 'ban_author' && $report->user) {
            $staffAuth->assertCanBanOrSuspend($request->user(), $report->user);
        }

        $actionText = DB::transaction(function () use ($request, $flag, $report, $action, $staffAuth) {
            if ($action === 'ban_author' && $report->user) {
                $report->user->forceFill(['is_banned' => true])->save();
                $staffAuth->revokeSessions($report->user);
                if (! $report->trashed()) {
                    $report->update(['status' => 'rejected']);
                }
                $text = 'Author banned and report rejected';
            } else {
                if (! $report->trashed()) {
                    $report->update(['status' => 'rejected']);
                }
                $text = $report->trashed()
                    ? 'Flag closed for withdrawn/deleted report'
                    : 'Report rejected and removed from safety scoring';
            }

            $flag->update([
                'status' => 'resolved',
                'reviewed_by' => $request->user()->id,
                'action_taken' => $text,
            ]);

            // Resolve other pending flags on this same report
            ReportFlag::where('report_id', $report->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'resolved',
                    'reviewed_by' => $request->user()->id,
                    'action_taken' => $text,
                ]);

            AuditLog::record($request->user()->id, 'report_flag.resolved', [
                'flag_id' => $flag->id,
                'report_id' => $report->id,
                'action' => $action,
                'report_trashed' => $report->trashed(),
            ]);

            return $text;
        }, 3);

        if (! $report->trashed()) {
            $scores->recalcAffectedBy($report);
        }

        return back()->with('status', __('Report flag resolved: :action.', ['action' => $actionText]));
    }
}
