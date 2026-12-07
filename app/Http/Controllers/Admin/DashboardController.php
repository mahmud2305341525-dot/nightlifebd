<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\NewsIncident;
use App\Models\Report;
use App\Models\SafeHaven;
use App\Models\User;
use App\Models\Venue;
use App\Services\AiTaskService;
use App\Services\IncidentEvaluationService;
use App\Support\PortableQuery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function __invoke(Request $request, IncidentEvaluationService $evaluator, AiTaskService $aiTasks)
    {
        $now = now();
        $thirtyDaysAgo = $now->copy()->subDays(30);
        $sevenDaysAgo = $now->copy()->subDays(7);

        // --- Production AI vs Moderator Evaluation ---
        $evalFrom = $request->input('eval_from');
        $evalTo = $request->input('eval_to');
        $evalCategory = $request->input('eval_category');
        $evalSource = $request->input('eval_source');
        $evaluation = $evaluator->evaluateProductionDecisions($evalFrom, $evalTo, $evalCategory, $evalSource);

        // --- Report statistics ---
        $reportCounts = Report::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->toArray();

        $totalReports = array_sum($reportCounts);

        // Reports by category (verified only, last 30 days)
        $reportsByCategory = Report::verified()
            ->where('created_at', '>=', $thirtyDaysAgo)
            ->whereNotNull('category')
            ->selectRaw('category, COUNT(*) as total')
            ->groupBy('category')
            ->orderByDesc('total')
            ->pluck('total', 'category')
            ->toArray();

        // Reports trend (last 30 days, per day)
        $reportsTrend = Report::query()
            ->where('created_at', '>=', $thirtyDaysAgo)
            ->selectRaw(PortableQuery::dateColumnExpr('created_at', DB::connection()).' as day, COUNT(*) as total')
            ->groupBy('day')
            ->orderBy('day')
            ->pluck('total', 'day')
            ->toArray();

        // Fill missing days with 0
        $trendFilled = [];
        for ($d = $thirtyDaysAgo->copy(); $d->lte($now); $d->addDay()) {
            $key = $d->toDateString();
            $trendFilled[$key] = $reportsTrend[$key] ?? 0;
        }

        // --- Venue statistics (single conditional aggregate query) ---
        $venueStats = Venue::query()
            ->selectRaw("
                COALESCE(SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END), 0) as approved_count,
                COALESCE(SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END), 0) as pending_count
            ")
            ->first();
        $venueCount = (int) ($venueStats->approved_count ?? 0);
        $pendingVenues = (int) ($venueStats->pending_count ?? 0);

        // Safety score distribution (histogram: 0-20, 20-40, 40-60, 60-80, 80-100)
        $scoreDistribution = Venue::approved()
            ->whereNotNull('safety_score')
            ->selectRaw("
                CASE
                    WHEN safety_score < 20 THEN '0-19'
                    WHEN safety_score < 40 THEN '20-39'
                    WHEN safety_score < 60 THEN '40-59'
                    WHEN safety_score < 80 THEN '60-79'
                    ELSE '80-100'
                END as bracket,
                COUNT(*) as total
            ")
            ->groupBy('bracket')
            ->pluck('total', 'bracket')
            ->toArray();

        // Ensure all brackets are present
        foreach (['0-19', '20-39', '40-59', '60-79', '80-100'] as $b) {
            $scoreDistribution[$b] = $scoreDistribution[$b] ?? 0;
        }

        // Top 5 hotspot venues (most verified incident reports in 30 days)
        $hotspots = Venue::approved()
            ->with('scores')
            ->withCount(['reports as incident_count' => function ($q) use ($thirtyDaysAgo) {
                $q->verified()->where('kind', 'incident')->where('created_at', '>=', $thirtyDaysAgo);
            }])
            ->orderByDesc('incident_count')
            ->limit(5)
            ->get()
            ->filter(fn ($v) => $v->incident_count > 0);

        // --- User & owner statistics (consolidated conditional aggregates) ---
        $driver = DB::connection()->getDriverName();
        $isBannedCondition = $driver === 'pgsql' ? 'is_banned IS TRUE' : 'is_banned = 1';

        $userStats = User::query()
            ->selectRaw("
                COUNT(*) as total_users,
                COALESCE(SUM(CASE WHEN updated_at >= ? THEN 1 ELSE 0 END), 0) as active_week,
                COALESCE(SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END), 0) as new_week,
                COALESCE(SUM(CASE WHEN {$isBannedCondition} THEN 1 ELSE 0 END), 0) as banned_users
            ", [$sevenDaysAgo, $sevenDaysAgo])
            ->first();
        $totalUsers = (int) ($userStats->total_users ?? 0);
        $activeUsersWeek = (int) ($userStats->active_week ?? 0);
        $newUsersWeek = (int) ($userStats->new_week ?? 0);
        $bannedUsers = (int) ($userStats->banned_users ?? 0);

        $queueCounts = DB::selectOne("
            SELECT
                (SELECT COUNT(*) FROM venue_owner_profiles) as total_owners,
                (SELECT COALESCE(SUM(CASE WHEN verification_status = 'pending' THEN 1 ELSE 0 END), 0) FROM venue_owner_profiles) as pending_owners,
                (SELECT COUNT(*) FROM vendor_profiles) as total_vendors,
                (SELECT COALESCE(SUM(CASE WHEN verification_status = 'pending' THEN 1 ELSE 0 END), 0) FROM vendor_profiles) as pending_vendors,
                (SELECT COUNT(*) FROM venue_claims WHERE status = 'pending') as pending_claims,
                (SELECT COUNT(*) FROM takedown_requests WHERE status = 'pending') as pending_takedowns,
                (SELECT COUNT(*) FROM report_appeals WHERE status = 'pending') as pending_appeals,
                (SELECT COUNT(*) FROM report_flags WHERE status = 'pending') as open_flags
        ");
        $registeredOwners = (int) ($queueCounts->total_owners ?? 0);
        $ownersAwaitingVerification = (int) ($queueCounts->pending_owners ?? 0);
        $registeredVendors = (int) ($queueCounts->total_vendors ?? 0);
        $vendorsPendingReview = (int) ($queueCounts->pending_vendors ?? 0);
        $pendingClaims = (int) ($queueCounts->pending_claims ?? 0);
        $pendingTakedowns = (int) ($queueCounts->pending_takedowns ?? 0);
        $pendingAppeals = (int) ($queueCounts->pending_appeals ?? 0);
        $openFlags = (int) ($queueCounts->open_flags ?? 0);

        $recentAuditEntries = AuditLog::with('user:id,name')->latest()->limit(10)->get();
        $ownerSafetyEdits = AuditLog::where('action', 'venue.safety_fields_changed')->where('created_at', '>=', $thirtyDaysAgo)->count();

        // --- Moderation stats ---
        $pendingReports = $reportCounts['pending'] ?? 0;
        $rawAvgExpr = match ($driver) {
            'sqlite' => 'AVG((julianday(verified_at) - julianday(created_at)) * 24) as avg_hours',
            'pgsql' => 'AVG(EXTRACT(EPOCH FROM (verified_at - created_at)) / 3600.0) as avg_hours',
            default => 'AVG(TIMESTAMPDIFF(SECOND, created_at, verified_at) / 3600.0) as avg_hours',
        };

        $avgResolutionHours = Report::whereNotNull('verified_at')
            ->where('verified_at', '>=', $thirtyDaysAgo)
            ->selectRaw($rawAvgExpr)
            ->value('avg_hours');
        $avgResolutionHours = $avgResolutionHours !== null ? round((float) $avgResolutionHours, 1) : null;

        // Recent moderation actions
        $recentActions = AuditLog::whereIn('action', ['report.verified', 'report.rejected'])
            ->with('user:id,name')
            ->latest()
            ->limit(8)
            ->get();
        $aiUsage = $aiTasks->usageSummary();

        $liveIntegrations = [
            [
                'key' => 'osm_venues',
                'name' => __('OpenStreetMap Venues'),
                'status' => 'active',
                'status_label' => __('Ready (No Key)'),
                'count' => Venue::where('source', 'osm')->count(),
                'last_synced' => Cache::get('nightlife:sync:osm_venues_at'),
                'sync_target' => 'osm_venues',
            ],
            [
                'key' => 'osm_havens',
                'name' => __('Safe Havens & MRT Transit'),
                'status' => 'active',
                'status_label' => __('Ready (No Key)'),
                'count' => SafeHaven::count(),
                'last_synced' => Cache::get('nightlife:sync:osm_havens_at') ?? Cache::get('nightlife:sync:osm_transit_at'),
                'sync_target' => 'osm_havens',
            ],
            [
                'key' => 'open_meteo',
                'name' => __('Open-Meteo Weather & AQI'),
                'status' => config('nightlife.live_environment_enabled', true) ? 'active' : 'disabled',
                'status_label' => config('nightlife.live_environment_enabled', true) ? __('Active (No Key)') : __('Disabled'),
                'count' => null,
                'last_synced' => Cache::get('nightlife:sync:env_at'),
                'sync_target' => null,
            ],
            [
                'key' => 'news_rss',
                'name' => __('Dhaka News RSS Advisories'),
                'status' => 'active',
                'status_label' => config('nightlife.live_news_enabled', false) ? __('Scheduled (Hourly)') : __('Manual / Ready'),
                'count' => NewsIncident::active()->count(),
                'last_synced' => Cache::get('nightlife:sync:news_at'),
                'sync_target' => 'news',
            ],
            [
                'key' => 'gemini',
                'name' => __('Google Gemini AI'),
                'status' => filled(config('services.gemini.key')) ? 'active' : 'missing_key',
                'status_label' => filled(config('services.gemini.key')) ? __('Active') : __('Fallback (Missing Key)'),
                'count' => $aiUsage['total'] ?? 0,
                'last_synced' => null,
                'sync_target' => null,
            ],
            [
                'key' => 'ors',
                'name' => __('OpenRouteService Routing'),
                'status' => filled(config('services.ors.key')) ? 'active' : 'missing_key',
                'status_label' => filled(config('services.ors.key')) ? __('Active') : __('Missing Key'),
                'count' => null,
                'last_synced' => null,
                'sync_target' => null,
            ],
            [
                'key' => 'tomtom',
                'name' => __('TomTom Live Traffic'),
                'status' => filled(config('services.tomtom.key')) ? 'active' : 'missing_key',
                'status_label' => filled(config('services.tomtom.key')) ? __('Active') : __('Missing Key'),
                'count' => null,
                'last_synced' => Cache::get('nightlife:sync:traffic_at'),
                'sync_target' => null,
            ],
            [
                'key' => 'google_places',
                'name' => __('Google Places Enricher'),
                'status' => filled(config('services.google_places.key')) ? 'active' : 'missing_key',
                'status_label' => filled(config('services.google_places.key')) ? __('Active') : __('Missing Key'),
                'count' => Venue::whereNotNull('google_place_id')->count(),
                'last_synced' => Cache::get('nightlife:sync:google_places_at'),
                'sync_target' => 'google_places',
            ],
        ];

        return view('admin.dashboard', compact(
            'reportCounts', 'totalReports', 'reportsByCategory', 'trendFilled',
            'venueCount', 'pendingVenues', 'scoreDistribution', 'hotspots',
            'totalUsers', 'activeUsersWeek', 'newUsersWeek', 'bannedUsers',
            'pendingReports', 'avgResolutionHours', 'recentActions',
            'evaluation', 'evalFrom', 'evalTo', 'evalCategory', 'evalSource', 'aiUsage', 'registeredOwners', 'ownersAwaitingVerification', 'registeredVendors', 'vendorsPendingReview', 'pendingClaims', 'pendingTakedowns',
            'pendingAppeals', 'openFlags', 'recentAuditEntries', 'ownerSafetyEdits', 'liveIntegrations'
        ));
    }
}
