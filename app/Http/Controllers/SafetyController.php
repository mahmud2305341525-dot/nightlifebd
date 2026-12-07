<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\SosRequest;
use App\Models\VendorProfile;
use App\Services\AlertService;
use App\Support\Geo;
use App\Support\PublicCatalogCache;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SafetyController extends Controller
{
    public function nearMe()
    {
        return view('near-me');
    }

    /** Nearest help points with distance and an ETA estimated at Dhaka traffic speed. */
    public function nearest(Request $request)
    {
        $d = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'type' => ['nullable', 'in:police,hospital,pharmacy'],
        ]);
        $speed = (float) config('nightlife.avg_speed_kmh', 20);

        $items = PublicCatalogCache::safeHavens()
            ->when($d['type'] ?? null, fn ($col, $t) => $col->where('type', $t))
            ->map(function ($h) use ($d, $speed) {
                $m = Geo::distance((float) $d['lat'], (float) $d['lng'], $h->lat, $h->lng);

                return [
                    'type' => $h->type, 'name' => $h->name, 'phone' => $h->phone, 'lat' => $h->lat, 'lng' => $h->lng,
                    'distance_m' => (int) round($m),
                    'eta_min' => max(1, (int) ceil(($m / 1000) / $speed * 60)),
                ];
            })
            ->sortBy('distance_m')->take(10)->values();

        return response()->json($items, 200, ['Cache-Control' => 'private, no-store']);
    }

    /** Nearest currently-live approved street vendors sorted by distance. */
    public function nearestVendors(Request $request)
    {
        $d = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $items = VendorProfile::currentlyLive()
            ->get(['id', 'stall_name', 'vendor_type', 'service_area', 'live_area_label', 'live_lat', 'live_lng', 'live_until', 'live_crowd_level'])
            ->map(function (VendorProfile $v) use ($d) {
                $m = Geo::distance((float) $d['lat'], (float) $d['lng'], (float) $v->live_lat, (float) $v->live_lng);

                return [
                    'id' => $v->id,
                    'stall_name' => $v->stall_name,
                    'type_label' => $v->typeLabel(),
                    'area_label' => $v->live_area_label ?: $v->service_area,
                    'crowd_level' => $v->live_crowd_level,
                    'live_until' => $v->live_until?->format('h:i A'),
                    'lat' => (float) $v->live_lat,
                    'lng' => (float) $v->live_lng,
                    'distance_m' => (int) round($m),
                    'url' => route('vendors.show', $v->id),
                ];
            })
            ->sortBy('distance_m')
            ->take(8)
            ->values();

        return response()->json($items, 200, ['Cache-Control' => 'private, no-store']);
    }

    public function sosPage(Request $request)
    {
        $user = $request->user();
        $contacts = $user ? ($user->loadMissing('emergencyContacts')->emergencyContacts) : collect();

        return response()
            ->view('sos.index', compact('contacts'))
            ->header('Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0');
    }

    public function emergencyData(Request $request)
    {
        $u = $request->user();
        $data = $request->validate([
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $havens = PublicCatalogCache::safeHavens()
            ->map(fn ($h) => [
                'type' => $h->type,
                'name' => $h->name,
                'lat' => $h->lat,
                'lng' => $h->lng,
                'phone' => $h->phone,
            ]);
        if (isset($data['lat'], $data['lng'])) {
            $havens = $havens->map(function (array $h) use ($data) {
                $h['_distance_m'] = (int) round(Geo::distance((float) $data['lat'], (float) $data['lng'], $h['lat'], $h['lng']));

                return $h;
            })->sortBy('_distance_m');
        }
        $havens = $havens->take((int) ($data['limit'] ?? 50))->values();

        return response()->json([
            'user_id' => $u->id,
            'user' => $u->name,
            'contacts' => $u->emergencyContacts->map->only(['name', 'phone', 'relation'])->values(),
            'havens' => $havens,
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function sos(Request $request, AlertService $alerts)
    {
        $d = $request->validate([
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'request_id' => ['nullable', 'string', 'max:64'],
        ]);
        $user = $request->user()->load('emergencyContacts');
        $sosRecord = null;

        // Atomic idempotency: combine Cache::add() with persistent DB uniqueness for multi-worker & race safety.
        if (! empty($d['request_id'])) {
            $requestId = (string) $d['request_id'];
            $cacheKey = 'sos_req_'.$user->id.'_'.$requestId;

            if (! Cache::add($cacheKey, 'processing', now()->addSeconds(60))) {
                return $this->duplicateSosResponse($user->emergencyContacts->count());
            }

            try {
                $sosRecord = DB::transaction(function () use ($user, $requestId) {
                    SosRequest::where('user_id', $user->id)
                        ->where('request_id', $requestId)
                        ->where('expires_at', '<=', now())
                        ->delete();

                    return SosRequest::create([
                        'user_id' => $user->id,
                        'request_id' => $requestId,
                        'status' => 'processing',
                        'expires_at' => now()->addSeconds(60),
                    ]);
                }, 3);
            } catch (UniqueConstraintViolationException) {
                return $this->duplicateSosResponse($user->emergencyContacts->count());
            }
        }

        $where = isset($d['lat'], $d['lng']) ? "https://maps.google.com/?q={$d['lat']},{$d['lng']}" : 'location unavailable';
        $msg = "SOS! {$user->name} needs help. Location: {$where}. / জরুরি! {$user->name} সাহায্য চাইছেন। অবস্থান: {$where}";

        $result = $alerts->notifyContacts($user, 'NightLifeBD SOS', $msg);

        $delivery = $result['delivery'];
        $totalAttempted = ($delivery['telegram']['attempted'] ?? 0)
            + ($delivery['email']['attempted'] ?? 0)
            + ($delivery['sms']['attempted'] ?? 0);
        $totalConfirmed = ($delivery['telegram']['confirmed'] ?? 0)
            + ($delivery['email']['confirmed'] ?? 0)
            + ($delivery['sms']['confirmed'] ?? 0);
        $totalFailed = ($delivery['telegram']['failed'] ?? 0)
            + ($delivery['email']['failed'] ?? 0)
            + ($delivery['sms']['failed'] ?? 0);

        $allConfiguredFailed = ($totalAttempted > 0 && $totalConfirmed === 0 && $totalFailed > 0);
        $deliveryStatus = match (true) {
            $totalAttempted === 0 => 'no_channels',
            $allConfiguredFailed => 'failed',
            $result['is_simulation'] => 'simulated_local',
            $totalFailed > 0 => 'partial',
            default => 'confirmed',
        };

        $payload = [
            'ok' => ! $allConfiguredFailed,
            'delivery_status' => $deliveryStatus,
            'delivery_confirmed' => ($totalConfirmed > 0 && ! $result['is_simulation']),
            'is_duplicate' => false,
            'delivery' => $delivery,
            'summary' => $result['summary'],
            'is_simulation' => $result['is_simulation'],
            'emergency_disclaimer' => __('Emergency services (999) are not automatically contacted. Call 999 directly for police/ambulance.'),
            'contacts' => $result['contacts'],
            'email' => $result['email'],
            'telegram' => $result['telegram'],
        ];

        if ($sosRecord) {
            $sosRecord->update([
                'status' => $allConfiguredFailed ? 'failed' : 'dispatched',
                'summary' => mb_substr((string) $result['summary'], 0, 255),
                'response_payload' => $payload,
            ]);
        }

        AuditLog::record($user->id, 'sos.triggered', [
            'lat' => null,
            'lng' => null,
            'has_coordinates' => isset($d['lat'], $d['lng']),
            'request_id' => $d['request_id'] ?? null,
            'delivery_status' => $deliveryStatus,
            'contacts' => $result['contacts_count'],
            'email' => $result['email'],
            'telegram' => $result['telegram'],
            'is_simulation' => $result['is_simulation'],
        ]);

        return response()->json($payload);
    }

    private function duplicateSosResponse(int $contactCount)
    {
        return response()->json([
            'ok' => true,
            'is_duplicate' => true,
            'summary' => __('Duplicate alert suppressed (already requested in the last 60 seconds).'),
            'emergency_disclaimer' => __('Emergency services (999) are not automatically contacted. Call 999 directly for police/ambulance.'),
            'contacts' => $contactCount,
            'email' => 0,
            'telegram' => 0,
        ]);
    }
}
