# 🌙 NightLifeBD — Bangla-First AI Safety Intelligence Web Application

A modern, production-hardened Laravel 12 application (installable Progressive Web App) turning real community nighttime experiences — submitted in **Bangla, English, or Banglish** — into actionable, explainable safety intelligence: a **time-aware, explainable venue safety score with evidence confidence levels**, **multi-objective safest vs. fastest walking & driving routes**, **live spatial heatmaps**, an **AI night planner (RAG)**, a **venue right-of-reply system**, and an **emergency safety toolkit** (SOS, live trip tracking, safety timer, fake call, and dead-man stale trip alerts).

**Team Error 404** — Daffodil International University (DIU), SE331 Software Engineering Design Capstone (Fall 2026)  
*Ridwan Mahmud (232-35-525) · Shahed Ahmed (232-35-033) · Maruf Ahmed (232-35-447)*

> ⚠️ **Safety Disclaimer**: Safety information is community-sourced and AI-assisted. It is strictly advisory and never replaces emergency services (**999**). Fictional records exist only when demo mode is explicitly enabled.

---

## 1. System Architecture & Workflows

### 1.1 High-Level Architecture
```mermaid
flowchart TD
    subgraph Client["Client Tier (PWA & Web)"]
        UI["Tailwind CSS + Alpine.js + Leaflet.js"]
        PWA["Service Worker (sw.js) + Web Manifest"]
        MobileNav["Mobile Bottom Navigation Bar"]
        BanglaFont["Bangla Typography (Hind Siliguri)"]
    end

    subgraph AppTier["Laravel 12 Application Tier"]
        Auth["Breeze + Spatie Roles (User, Partner, Safety Admin, Super Admin)"]
        Rtr["Web & API Controllers + Rate Limiters"]
        Jobs["Asynchronous Queue Workers (AnalyzeReportJob)"]
        Cron["Console Scheduler (safety:check-timers, trips:check-stale, safety:recalculate)"]
    end

    subgraph AIService["AI & NLP Pipeline"]
        Gemini["Google Gemini 3.x Flash (Cloud LLM)"]
        Local["Local Lexicon Analyzer (Offline Fallback)"]
        Eval["IncidentEvaluationService (Confusion Matrix, F1, Accuracy)"]
    end

    subgraph RoutingEngine["Routing & Spatial Intelligence"]
        ORS["OpenRouteService (Car & Pedestrian GeoJSON)"]
        OSRM["Project-OSRM (Explicit Demo-Only Fallback)"]
        RouteScore["RouteService (~50m Sampling + 30% Detour Cap)"]
    end

    subgraph StorageTier["Data & Persistence Tier"]
        DB[(Database: MySQL; SQLite for tests and local fallback)]
        AuditLog[(Audit Trail & Versioned Decisions)]
        Backups[(Automated Pre-Migration Backups)]
    end

    UI --> Rtr
    Rtr --> Auth
    Rtr --> Jobs
    Jobs --> Gemini
    Gemini -.->|Quota/Network Error| Local
    Jobs --> StorageTier
    Rtr --> RouteScore
    RouteScore --> ORS
    RouteScore -.->|Fallback| OSRM
    Cron --> StorageTier
    Cron --> Rtr
    Jobs --> Eval
```

---

### 1.2 AI Incident Classification & Guardrail Pipeline
```mermaid
flowchart LR
    A["User Incident Report<br/>(Bangla / English / Banglish)"] --> B["Deep Binary & Validation<br/>(500 chars max, anti-burst cooldown)"]
    B --> C["AnalyzeReportJob (Async Queue)"]
    C --> D{"Gemini API<br/>Available?"}
    D -- Yes --> E["Gemini Structured JSON<br/>(Category, Severity 1-5, Spam Prob)"]
    D -- No / Error --> F["Local Lexicon Analyzer<br/>(Offline Dictionary & Regex Fallback)"]
    E --> G["Embeddings & Duplicate Detection<br/>(Cosine similarity &le;200m / 48h)"]
    F --> G
    G --> H["Moderator Verification Queue<br/>(Sorted by AI Severity & Flagged Status)"]
    H --> I{"Moderator<br/>Decision"}
    I -- Verified --> J["Update Laplace Trust & Recalculate Venue Safety Scores"]
    I -- Rejected --> K["Lower Reporter Trust & Audit Decision"]
```

---

### 1.3 Explainable Safety Score & Confidence Engine
```mermaid
flowchart TD
    subgraph Baseline["1. Venue Checklist Baseline (Max 100)"]
        V["Base (40) + CCTV (+20) + Security Guard (+20) + Lighting (1-5 &times; 4)"]
    end

    subgraph TimeOfDay["2. Time-of-Day Adjustment"]
        T["Day: +10 | Evening: &plusmn;0 | Night: &minus;5 | Late Night: &minus;10"]
    end

    subgraph CommunityRisk["3. Verified Community Risk Penalty"]
        R["Risk = &Sigma; [ Severity &times; Laplace Trust &times; e^(-age/30d) &times; Time Weight &times; Dupe Boost ]"]
        AbuseCap["Anti-Manipulation Safeguard:<br/>Uncorroborated single-reporter penalty capped at risk &le; 11.0"]
        SelfDupe["Duplicate by same author = 0% boost<br/>Duplicate by other author = up to +75% boost"]
    end

    subgraph FinalScore["4. Clamped Score & Badges"]
        Calc["Final = clamp(Baseline + TimeOfDay &minus; 5 &times; Risk, 0, 100)"]
        Safe["&ge; 70 : Safe (Green)"]
        Mod["&ge; 45 : Moderate (Amber)"]
        Caut["< 45 : Caution (Red)"]
    end

    subgraph Confidence["5. Evidence Confidence Indicator (Separated)"]
        Low["Low Confidence: < 5 independent reporters or 0 reports"]
        Moderate["Moderate Confidence: 5–14 independent reporters + recent data"]
        High["High Confidence: &ge; 15 independent reporters + active corroboration"]
    end

    Baseline --> FinalScore
    TimeOfDay --> FinalScore
    CommunityRisk --> AbuseCap --> FinalScore
    SelfDupe --> CommunityRisk
    FinalScore --> Safe
    FinalScore --> Mod
    FinalScore --> Caut
```

---

## 2. Completed Master Development Phases

### Phase 1: Security and Database Reliability
* **Environment Security**: Excluded `.env` from Git tracking and distributable archives; `.env.example` verified with placeholders; local keys kept intact.
* **Database Integrity**:
  * Added self-referencing foreign key on `reports.duplicate_of` with `restrictOnDelete()` and Eloquent duplicate promotion lifecycle hook (earliest duplicate promoted to root upon parent deletion).
  * Added MySQL/SQLite CHECK constraints: `reports.severity` (1–5), `reports.rating` (1–5), `venues.lighting` (1–5), and `venues.price_tier` (1–3).
  * Added `SoftDeletes` on reports preserving historical evidence.
* **Flash-Free Dark Mode**: Instant theme initialization before page render avoiding FOUC; synchronized toggle icons (`🌙`/`☀️`) across navigation, guest layouts, and modals.
* **WCAG AA Accessibility**: Accessible safety badge component (`<x-badge />`) with icons, semantic labels, `role="status"`, and contrast-compliant palettes.

### Phase 2: Safety Intelligence and Trust System
* **Safety-Score Confidence System**:
  * Distinct 3-tier confidence indicator (`Low`, `Moderate`, `High`) representing corroboration strength, independent reporters, and recency ($\le 60$ days).
  * Venues with 0 community reports explicitly explain that score is derived solely from physical security features.
  * Duplicate reports count as corroboration for parent reports but are strictly excluded from independent reporter counts.
* **Abuse Resistance & Trust Hardening**:
  * Laplace trust score bounded between $[0.10, 0.90]$ in `User::recalcTrust()`.
  * Duplicate boost strictly requires `user_id != root->user_id` (self-duplicates yield 0% boost).
  * Uncorroborated single-reporter penalty damping (capped at `risk = 11.0` until independent multi-user corroboration).
  * 24-hour per-user, per-venue report cooldown to prevent targeted score harassment.
  * Velocity burst detector ($\ge 3$ reports in 10 minutes) automatically flags reports with `needs_review = true` and records audit entries.
* **AI vs. Moderator Evaluation Dashboard**:
  * Persists raw AI classifications (`ai_category`, `ai_severity`) alongside human-moderated outcomes.
  * Interactive admin evaluation dashboard computing Category Accuracy, Macro F1-Score, Severity Agreement (MAE), $7 \times 7$ Confusion Matrix, and Head-to-Head Comparison (Gemini AI vs. Local Lexicon Analyzer).

### Phase 3: New Functionality
* **Walking Route Functionality**: Pedestrian profiles on OpenRouteService (`foot-walking`) and OSRM with realistic walking speed calculation ($1.33\text{ m/s}$), mode selector toggle (🚗 Driving / 🚶 Walking), and mode-specific caching.
* **Venue Right-of-Reply**: `report_responses` table allowing authorized venue owners to post official statements on reports regarding their venues; includes moderator approval/rejection queue and public display callouts.
* **Pending Report Management**: Report authors can view, edit, or withdraw their own pending reports; edits reset classifications and automatically re-dispatch `AnalyzeReportJob`; verified or rejected reports are locked against edits.
* **Abuse Reporting (Flagging)**: Community report flagging system with unique constraint `['report_id', 'user_id']` preventing repeat flags, auto-elevation to `needs_review` upon $\ge 3$ flags, and an admin moderation queue with dismissal, report rejection, and user ban actions.
* **Stale Live-Trip Emergency Alerts**: Inactive trip monitor (`trips:check-stale`) alerting emergency contacts when an active trip stops pinging for 15+ minutes or stalls past duration; includes dead-man switch deduplication (`stale_alerted_at`).
* **Data Privacy, Export & Safe Deletion**: Self-service JSON personal data export (`GET /profile/export`); safe account deletion disassociating community reports (`user_id = null`, `is_anonymous = true`) to preserve community venue safety scores without foreign key errors.

* **Strict Two-Way User vs. Vendor Role Firewall**: Isolated customer experience (`layouts/app.blade.php`) and Street & Pop-Up Vendor Portal (`layouts/vendor.blade.php` under `/vendor/*`). Regular users, partners, and admins are blocked from vendor portal mutations (`403`/`404`), while vendor accounts cannot reserve pickup tokens, post reviews, or view consumer safety widgets.
* **Street & Pop-Up Vendor Portal (`/vendor/*`)**: Dedicated stall onboarding (`vendor/register`), admin verification queue, live location drop shifts (`vendor_live_sessions` bounded strictly to Dhaka bounds), live menu availability toggles, Flash Deals (`VND-XXXXXX`), event booth applications, and customer feedback insights.
* **Quick Pickup Queue Tokens (`PKP-*`) with Zero-Refresh Live Sync**: Users reserve pre-queued items on `/vendors/{vendor}` with server-calculated BDT totals; live status updates (`Queued` → `Preparing` → `Ready for Pickup` → `Picked Up`) auto-sync every 6 seconds via stateless JSON endpoints (`/my-pickups/live` & `/vendor/orders/live`, automatically paused when tabs are hidden).
* **Bangla QR Digital Counter**: Vendors upload stall Bangla QR / MFS images and filterable cashless badges (`/vendors?bangla_qr=1`) so customers can pay safely late at night without carrying cash.
* **Dhaka MRT Line 6 Last-Train Catcher**: Real-time Sat–Thu vs. Friday metro timetable countdowns (Uttara North ↔ Motijheel), nearest MRT station lookup, and proactive late-night safe-road detour advice across `/dashboard`, `/route`, and `/planner`.
* **OpenFreeMap WebGL Vector Maps + Route Safety Corridor Proof**: Crisp GPU-accelerated OpenFreeMap vector `Fiord` (Night Navigation) and `Liberty` (Street) layers via `@maplibre/maplibre-gl-leaflet` plus Esri Satellite Hybrid, animated A → B corridor flow lines, up to 8 closest verified Corridor Safe Havens (`<= 400 m`), clickable turn-by-turn OpenRouteService directions, and TomTom Live Traffic overlays.
* **Live External Intelligence & Bilingual Support**: Open-Meteo Dhaka Weather & AQI, Google Gemini AI with offline Banglish/Bangla lexicon fallback, HeiGIT OpenRouteService + OSRM routing, TomTom traffic flow tiles, and full English / Bengali (`EN` / `বাং`) localization with Hind Siliguri typography.

---

## 3. Quick Start (Windows / Local Development)

### One-Click Launchers (Root Directory)
* **`RUN_APP.bat`**: Automatic Windows launcher verifying PHP, creating `.env` from `.env.example` if missing, preferring MySQL (with SQLite as a local fallback), running pending migrations, linking `public/storage`, and starting `http://127.0.0.1:8000`.
* **`RESET_DEMO_DATA.bat`**: Resets demo trips, timers, and flags against `database/database.sqlite` without wiping seed data.

### Manual Setup
```bash
cd nightlifebd-main
composer install
npm install
copy .env.example .env
php artisan key:generate
php artisan migrate
php artisan storage:link
npm run build
php artisan serve --host=127.0.0.1 --port=8000
```

### Demo Login Cheat Sheet (Local Demo Seed Only)

| Role | Portal URL | Demo Email | Demo Password | Lands On |
| :--- | :--- | :--- | :--- | :--- |
| **Regular User** | `/login` | `user@test.com` | `password` | `/dashboard` |
| **Venue Partner** | `/login` | `partner@test.com` | `password` | `/partner/dashboard` |
| **Admin (`super_admin`)** | `/login` | `admin@test.com` | `password` | `/admin` |
| **Street Vendor (`vendor`)** | `/vendor/login` | `vendor@nightlifebd.test` | `Vendor@2026!` | `/vendor/dashboard` |

> **Security Note**: Never commit `.env`, `database/database.sqlite`, or live API keys. Leave optional keys (`GEMINI_API_KEY`, `ORS_API_KEY`, `TOMTOM_API_KEY`) blank in `.env` to run cleanly in offline/fallback mode.

---

## 4. Test Suite & Verification

Run the automated PHPUnit test suite and code style check before pushing:

```bash
php artisan test
composer lint
npm run build
```

---

## 5. Technology Stack

- **Framework**: Laravel 12 (PHP 8.2+)
- **Frontend**: Blade, Tailwind CSS (Class Dark Mode), Alpine.js, Leaflet.js + MapLibre GL (`@maplibre/maplibre-gl-leaflet`)
- **Typography**: Figtree (English) & Hind Siliguri / Noto Sans Bengali (Bangla)
- **AI & Live Data**: Configurable Google Gemini model + offline Bangla/Banglish keyword fallback, Open-Meteo Weather & AQI, News RSS feeds
- **Spatial & Routing**: OpenFreeMap WebGL Vector (`Fiord` / `Liberty`), Esri Satellite Hybrid, OpenRouteService (turn-by-turn + GeoJSON), TomTom Live Traffic tiles, demo-only OSRM fallback
- **Database**: MySQL UTF8MB4 by default; SQLite for tests and local fallback
- **Testing**: PHPUnit 11 / Laravel Testing Framework

## Real-Mode Setup

1. Copy `.env.example` to `.env`, set `APP_DEBUG=false`, and generate an app key.
2. Set `NIGHTLIFE_DEMO_ENABLED=false`.
3. Run `php artisan migrate --force` and `php artisan storage:link`.
4. Run `php artisan admin:create --email=admin@example.com`.
5. Import real public reference data:
   ```bash
   php artisan havens:import
   php artisan venues:import --area="Dhaka Metropolitan"
   ```
6. Configure production routing/AI keys (`ORS_API_KEY`, `TOMTOM_API_KEY`, `GEMINI_API_KEY`) and SMTP/transactional mail.
7. Run `php artisan nightlife:preflight`, `php artisan test`, `composer lint`, and `npm run build` before deployment.

## Account types and environment admin

Registration offers `Normal user` and `Venue owner`. Owner accounts receive both `user` and `venue_partner` roles and a pending venue-owner profile. Existing normal-user routes remain available to owners.

Set the environment-managed super administrator in `.env`:

```env
ADMIN_NAME="NightLifeBD Admin"
ADMIN_EMAIL=admin@nightlifebd.local
ADMIN_PASSWORD=ChangeMe-Strong#2026
```

After changing `ADMIN_EMAIL` or `ADMIN_PASSWORD`, run `php artisan admin:sync` or `php artisan db:seed --class=AdminSeeder --force`. Password changes apply on re-sync; changing the email replaces the managed admin only when another super administrator remains.

Demo accounts, fictional venues, fictional reports, and fictional events are not seeded by `DatabaseSeeder`.
