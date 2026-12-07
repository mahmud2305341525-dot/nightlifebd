<?php

namespace App\Jobs;

use App\Models\Report;
use App\Services\IncidentPhotoService;
use App\Services\ReportAnalyzer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class AnalyzeReportJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    public int $maxExceptions = 2;

    public int $uniqueFor = 120;

    public function __construct(public int $reportId) {}

    public function uniqueId(): string
    {
        return 'analyze-report-'.$this->reportId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30];
    }

    public function handle(ReportAnalyzer $analyzer, ?IncidentPhotoService $photoService = null): void
    {
        $report = Report::find($this->reportId);
        if (! $report) {
            return;
        }

        $analyzer->analyze($report);
        ($photoService ?? app(IncidentPhotoService::class))->analyzeStoredPhotosForReport($report);
    }

    public function failed(\Throwable $e): void
    {
        Report::whereKey($this->reportId)->update(['needs_review' => true, 'analysis_source' => 'failed']);
        Log::warning('AnalyzeReportJob failed', [
            'report_id' => $this->reportId,
            'exception' => class_basename($e),
        ]);
    }

    /** Run now-after-response (default) or via the database queue, depending on config. */
    public static function send(int $reportId): void
    {
        if (config('nightlife.use_queue')) {
            static::dispatch($reportId);
        } else {
            static::dispatchAfterResponse($reportId);
        }
    }
}
