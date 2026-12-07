<?php

return [
    'admin' => [
        'name' => env('ADMIN_NAME', 'NightLifeBD Admin'),
        'email' => env('ADMIN_EMAIL'),
        'password' => env('ADMIN_PASSWORD'),
    ],
    /*
    |--------------------------------------------------------------------------
    | Demo Mode
    |--------------------------------------------------------------------------
    | Dedicated configuration setting to enable demo routes, presentation hubs,
    | and scenario simulation. Defaults strictly to FALSE.
    | Never automatically enabled by local environment or APP_DEBUG alone.
    */
    'demo_enabled' => (bool) env('NIGHTLIFE_DEMO_ENABLED', false),
    'ai_enabled' => (bool) env('NIGHTLIFE_AI_ENABLED', true),
    'ai_circuit_failures' => (int) env('NIGHTLIFE_AI_CIRCUIT_FAILURES', 3),
    'ai_circuit_minutes' => (int) env('NIGHTLIFE_AI_CIRCUIT_MINUTES', 10),
    'duplicate_vector_store' => env('NIGHTLIFE_DUPLICATE_VECTOR_STORE', 'sql'),
    'require_real_mail' => (bool) env('NIGHTLIFE_REQUIRE_REAL_MAIL', false),
    'require_sms' => (bool) env('NIGHTLIFE_REQUIRE_SMS', false),
    'payments_driver' => env('NIGHTLIFE_PAYMENTS_DRIVER', 'none'),
    'currency' => strtoupper((string) env('NIGHTLIFE_CURRENCY', 'BDT')),
    'mock_webhook_secret' => env('NIGHTLIFE_MOCK_WEBHOOK_SECRET'),
    'export_require_reauth' => (bool) env('NIGHTLIFE_EXPORT_REQUIRE_REAUTH', false),
    'catalog_cache_ttl' => max(30, (int) env('NIGHTLIFE_CATALOG_CACHE_TTL', 300)),
    'retention' => [
        'trip_pings_hours' => max(1, (int) env('NIGHTLIFE_RETENTION_TRIP_PINGS_HOURS', 72)),
        'sos_requests_hours' => max(1, (int) env('NIGHTLIFE_RETENTION_SOS_HOURS', 24)),
        'alert_deliveries_days' => max(1, (int) env('NIGHTLIFE_RETENTION_ALERT_DELIVERIES_DAYS', 90)),
        'event_notifications_days' => max(1, (int) env('NIGHTLIFE_RETENTION_EVENT_NOTIFICATIONS_DAYS', 60)),
        'rejected_report_photos_days' => max(1, (int) env('NIGHTLIFE_RETENTION_REJECTED_PHOTOS_DAYS', 30)),
        'temp_exports_minutes' => max(1, (int) env('NIGHTLIFE_RETENTION_TEMP_EXPORTS_MINUTES', 60)),
        'retain_financial_and_audit_logs' => true,
    ],
    'routing_driver' => env('NIGHTLIFE_ROUTING_DRIVER', 'ors'),

    /*
    |--------------------------------------------------------------------------
    | Queue Mode
    |--------------------------------------------------------------------------
    | false = AI analysis runs synchronously after the HTTP response
    |         (no queue worker needed — best for demos and local dev)
    | true  = Jobs go to the database queue; run `php artisan queue:work`
    */
    'use_queue' => (bool) env('NIGHTLIFE_USE_QUEUE', false),

    /*
    |--------------------------------------------------------------------------
    | Duplicate Detection Thresholds
    |--------------------------------------------------------------------------
    | Cosine similarity above which two reports are treated as the same incident.
    | Gemini embeddings are higher quality so their threshold is tighter.
    */
    'duplicate_threshold' => ['gemini' => 0.85, 'local' => 0.60],

    /*
    |--------------------------------------------------------------------------
    | Route Detour Limit
    |--------------------------------------------------------------------------
    | Routes more than this fraction longer than the fastest are never
    | recommended as the "safest route". 1.30 = 30% longer.
    */
    'max_detour' => env('NIGHTLIFE_MAX_DETOUR', 1.30),

    /*
    |--------------------------------------------------------------------------
    | Active Safety Tool Limits
    |--------------------------------------------------------------------------
    | Maximum active running safety timers and concurrent live trips permitted
    | per user to prevent notification spam and telemetry desynchronization.
    */
    'max_active_timers' => (int) env('NIGHTLIFE_MAX_ACTIVE_TIMERS', 1),
    'max_active_trips' => (int) env('NIGHTLIFE_MAX_ACTIVE_TRIPS', 1),

    /*
    |--------------------------------------------------------------------------
    | Night Planner — Price Tier Costs (BDT per person per stop)
    |--------------------------------------------------------------------------
    | 1 = budget venues, 2 = mid-range, 3 = premium.
    | Used by NightPlannerService to estimate trip budgets.
    */
    'tier_cost' => [1 => 300, 2 => 700, 3 => 1500, 4 => 2800],

    /*
    |--------------------------------------------------------------------------
    | Real-World Live Data Integration Suite
    |--------------------------------------------------------------------------
    */
    'live_environment_enabled' => (bool) env('NIGHTLIFE_LIVE_ENV_ENABLED', true),
    'live_env_cache_minutes' => max(5, (int) env('NIGHTLIFE_LIVE_ENV_CACHE_MINUTES', 20)),
    'live_news_enabled' => (bool) env('NIGHTLIFE_LIVE_NEWS_ENABLED', false),
    'news_cache_minutes' => max(15, (int) env('NIGHTLIFE_NEWS_CACHE_MINUTES', 60)),
    'news_rss_feeds' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'NIGHTLIFE_NEWS_RSS_FEEDS',
        implode(',', [
            'https://news.google.com/rss/search?q=(Gulshan+OR+Banani+OR+Dhanmondi+OR+Mirpur+OR+Uttara+OR+Farmgate+OR+Mohammadpur+OR+Motijheel+OR+Shahbagh+OR+Mohakhali+OR+Badda+OR+Rampura+OR+Jatrabari+OR+Tejgaon+OR+"Old+Dhaka")+(accident+OR+fire+OR+mugging+OR+snatching+OR+robbery+OR+traffic+OR+roadblock)+when:7d+-cricket+-bpl+-election+-court+-parliament+-budget&hl=en-BD&gl=BD&ceid=BD:en',
            'https://news.google.com/rss/search?q=(%E0%A6%97%E0%A7%81%E0%A6%B2%E0%A6%B6%E0%A6%BE%E0%A6%A8+OR+%E0%A6%AC%E0%A6%A8%E0%A6%BE%E0%A6%A8%E0%A7%80+OR+%E0%A6%A7%E0%A6%BE%E0%A6%A8%E0%A6%AE%E0%A6%A8%E0%A7%8D%E0%A6%A1%E0%A6%BF+OR+%E0%A6%AE%E0%A6%BF%E0%A6%B0%E0%A6%AA%E0%A7%81%E0%A6%B0+OR+%E0%A6%89%E0%A6%A4%E0%A7%8D%E0%A6%A4%E0%A6%B0%E0%A6%BE+OR+%E0%A6%AB%E0%A6%BE%E0%A6%B0%E0%A7%8D%E0%A6%AE%E0%A6%97%E0%A7%87%E0%A6%9F+OR+%E0%A6%AE%E0%A7%8B%E0%A6%B9%E0%A6%BE%E0%A6%AE%E0%A7%8D%E0%A6%AE%E0%A6%A6%E0%A6%AA%E0%A7%81%E0%A6%B0+OR+%E0%A6%AE%E0%A6%A4%E0%A6%BF%E0%A6%9D%E0%A6%BF%E0%A6%B2+OR+%E0%A6%B6%E0%A6%BE%E0%A6%B9%E0%A6%AC%E0%A6%BE%E0%A6%97+OR+%E0%A6%AF%E0%A6%BE%E0%A6%A4%E0%A7%8D%E0%A6%B0%E0%A6%BE%E0%A6%AC%E0%A6%BE%E0%A6%A1%E0%A6%BC%E0%A7%80+OR+%22%E0%A6%AA%E0%A7%81%E0%A6%B0%E0%A6%BE%E0%A6%A8+%E0%A6%A2%E0%A6%BE%E0%A6%95%E0%A6%BE%22)+(%E0%A6%A6%E0%A7%81%E0%A6%B0%E0%A7%8D%E0%A6%98%E0%A6%9F%E0%A6%A8%E0%A6%BE+OR+%E0%A6%86%E0%A6%97%E0%A7%81%E0%A6%A8+OR+%E0%A6%9B%E0%A6%BF%E0%A6%A8%E0%A6%A4%E0%A6%BE%E0%A6%87+OR+%E0%A6%A1%E0%A6%BE%E0%A6%95%E0%A6%BE%E0%A6%A4%E0%A6%BF+OR+%E0%A6%AF%E0%A6%BE%E0%A6%A8%E0%A6%9C%E0%A6%9F+OR+%E0%A6%85%E0%A6%AC%E0%A6%B0%E0%A7%8B%E0%A6%A7)+when:7d+-cricket+-bpl+-election+-court&hl=bn&gl=BD&ceid=BD:bn',
            'https://news.google.com/rss/search?q=Dhaka+(mugging+OR+snatching+OR+robbery+OR+accident+OR+fire+OR+harassment+OR+roadblock+OR+waterlogging)+when:7d+-diplomacy+-embassy+-india+-russia+-ukraine+-gaza+-minister+-parliament+-election+-cricket+-bpl+-court+-bail+-politician+-proposal&hl=en-BD&gl=BD&ceid=BD:en',
            'https://news.google.com/rss/search?q=%E0%A6%A2%E0%A6%BE%E0%A6%95%E0%A6%BE+(%E0%A6%9B%E0%A6%BF%E0%A6%A8%E0%A6%A4%E0%A6%BE%E0%A6%87+OR+%E0%A6%A6%E0%A7%81%E0%A6%B0%E0%A7%8D%E0%A6%98%E0%A6%9F%E0%A6%A8%E0%A6%BE+OR+%E0%A6%85%E0%A6%97%E0%A7%8D%E0%A6%A8%E0%A6%BF%E0%A6%95%E0%A6%BE%E0%A6%A3%E0%A7%8D%E0%A6%A1+OR+%E0%A6%86%E0%A6%97%E0%A7%81%E0%A6%A8+OR+%E0%A6%AF%E0%A6%BE%E0%A6%A8%E0%A6%9C%E0%A6%9F+OR+%E0%A6%85%E0%A6%AC%E0%A6%B0%E0%A7%8B%E0%A6%A7+OR+%E0%A6%A1%E0%A6%BE%E0%A6%95%E0%A6%BE%E0%A6%A4%E0%A6%BF+OR+%E0%A6%9C%E0%A6%B2%E0%A6%BE%E0%A6%AC%E0%A6%A6%E0%A7%8D%E0%A6%A7%E0%A6%A4%E0%A6%BE)+when:7d+-diplomacy+-embassy+-india+-russia+-ukraine+-gaza+-minister+-parliament+-election+-cricket+-bpl+-court+-bail+-politician&hl=bn&gl=BD&ceid=BD:bn',
        ])
    ))))),
    'live_traffic_enabled' => (bool) env('NIGHTLIFE_LIVE_TRAFFIC_ENABLED', true),
    'live_traffic_cache_minutes' => max(1, (int) env('NIGHTLIFE_LIVE_TRAFFIC_CACHE_MINUTES', 5)),
    'google_places_daily_limit' => max(1, (int) env('NIGHTLIFE_GOOGLE_PLACES_DAILY_LIMIT', 100)),
    'osm_auto_sync_enabled' => (bool) env('NIGHTLIFE_OSM_AUTO_SYNC_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Average Traffic Speed for ETA Calculation
    |--------------------------------------------------------------------------
    | Used by SafetyController::nearest() to estimate travel time to
    | the nearest police station / hospital / pharmacy in Dhaka traffic.
    */
    'avg_speed_kmh' => env('NIGHTLIFE_AVG_SPEED_KMH', 20),

    'security' => [
        'csp_enabled' => (bool) env('NIGHTLIFE_CSP_ENABLED', true),
        'csp_mode' => env('NIGHTLIFE_CSP_MODE', 'enforce'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Safety Score Bucket Adjustments
    |--------------------------------------------------------------------------
    | Added to the base score per time bucket (documented here for reference —
    | the live values live in SafetyScoreService::BUCKET_ADJUST).
    | day => +10, evening => 0, night => -5, late => -10
    */

    /*
    |--------------------------------------------------------------------------
    | Dependency Availability Summary (for demo / README reference)
    |--------------------------------------------------------------------------
    | GEMINI_API_KEY   → LLM analysis, embeddings, planner, venue coach
    |                    Without it: LocalAnalyzer keyword fallback
    | ORS_API_KEY      → OpenRouteService alternatives
    |                    Without it: public OSRM demo server
    | TELEGRAM_BOT_TOKEN → Telegram SOS alerts
    |                    Without it: email-only (log driver)
    | APP_URL (tunnel) → Live trip links work for contacts
    |                    Without it: trip links only work on same LAN
    */
];
