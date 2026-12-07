<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Report;
use App\Models\ReportPhoto;
use App\Services\ReportAnalyzer;
use App\Services\SafetyScoreService;
use Illuminate\Http\Request;

class ReportModerationController extends Controller
{
    public function index(Request $request)
    {
        $status = in_array($request->input('status'), ['pending', 'verified', 'rejected'], true) ? $request->input('status') : 'pending';

        $reports = Report::with(['user:id,name,trust_score', 'venue:id,name', 'original:id,summary_en', 'photos'])
            ->withCount('duplicates')
            ->where('status', $status)
            ->orderByRaw('CASE WHEN severity IS NULL THEN 1 ELSE 0 END')       // un-analysed last
            ->orderByDesc('severity')
            ->orderByDesc('created_at')
            ->paginate(15)->withQueryString();
        Report::where('status', 'pending')
            ->whereNull('assigned_to')
            ->whereKey($reports->getCollection()->pluck('id'))
            ->update([
                'assigned_to' => $request->user()->id,
                'moderator_due_at' => now()->addHours(24),
            ]);

        return view('admin.reports', ['reports' => $reports, 'status' => $status]);
    }

    public function verify(Request $request, Report $report, SafetyScoreService $score)
    {
        return $this->decide($request, $report, 'verified', $score);
    }

    public function reject(Request $request, Report $report, SafetyScoreService $score)
    {
        return $this->decide($request, $report, 'rejected', $score);
    }

    public function analyze(Report $report, ReportAnalyzer $analyzer)
    {
        $analyzer->analyze($report);

        return back()->with('status', __('Report analysed.'));
    }

    private function decide(Request $request, Report $report, string $status, SafetyScoreService $score)
    {
        $d = $request->validate([
            'category' => ['nullable', 'string', 'in:'.implode(',', Report::CATEGORIES)],
            'severity' => ['nullable', 'integer', 'between:1,5'],
            'moderator_notes' => ['nullable', 'string', 'max:255'],
        ]);

        $updates = [
            'status' => $status,
            'verified_by' => $request->user()->id,
            'verified_at' => now(),
            'needs_review' => false,
        ];

        $overridden = false;
        if (! empty($d['category']) && $d['category'] !== $report->category) {
            $updates['category'] = $d['category'];
            $overridden = true;
        }
        if (! empty($d['severity']) && (int) $d['severity'] !== (int) $report->severity) {
            $updates['severity'] = (int) $d['severity'];
            $overridden = true;
        }

        $report->update($updates);

        if ($status === 'rejected') {
            $report->photos()->update([
                'is_public' => false,
                'published_at' => null,
                'published_by' => null,
            ]);
        }

        $report->user?->recalcTrust();

        AuditLog::record($request->user()->id, "report.{$status}", [
            'report_id' => $report->id,
            'category' => $report->category,
            'severity' => $report->severity,
            'overridden' => $overridden,
            'moderator_notes' => $d['moderator_notes'] ?? null,
        ]);

        $score->recalcAffectedBy($report->load('venue'));

        return back()->with('status', $status === 'verified' ? __('Report verified. Safety scores updated.') : __('Report rejected.'));
    }

    public function publishPhoto(Request $request, ReportPhoto $photo)
    {
        $report = $photo->report;
        if (! $report || $report->status !== 'verified') {
            if ($request->expectsJson()) {
                return response()->json(['message' => __('Only photos on verified reports can be published.')], 422);
            }

            return back()->withErrors(['photo' => __('Only photos on verified reports can be published.')]);
        }

        $photo->update([
            'is_public' => true,
            'published_at' => now(),
            'published_by' => $request->user()->id,
        ]);

        AuditLog::record($request->user()->id, 'report_photo.published', [
            'report_id' => $photo->report_id,
            'report_photo_id' => $photo->id,
        ]);

        return back()->with('status', __('Photo approved for public display.'));
    }

    public function unpublishPhoto(Request $request, ReportPhoto $photo)
    {
        $photo->update([
            'is_public' => false,
            'published_at' => null,
            'published_by' => null,
        ]);

        AuditLog::record($request->user()->id, 'report_photo.unpublished', [
            'report_id' => $photo->report_id,
            'report_photo_id' => $photo->id,
        ]);

        return back()->with('status', __('Photo made private.'));
    }
}
