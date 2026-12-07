<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ReportAppeal;
use App\Models\ReportFlag;
use App\Models\SosRequest;
use App\Models\VendorPickupOrder;
use App\Models\VenueClaim;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DataPrivacyController extends Controller
{
    public function export(Request $request): HttpResponse
    {
        $user = $request->user();

        $requireReauth = $request->isMethod('post')
            || app()->isProduction()
            || (bool) config('nightlife.export_require_reauth', false);

        if ($requireReauth) {
            $request->validate([
                'current_password' => ['required', 'current_password'],
            ]);
        }

        $ownerProfile = $user->ownerProfile()->first();
        $vendorProfile = $user->vendorProfile()
            ->with(['menuItems', 'deals', 'booths.event:id,title', 'pickupOrders' => fn ($q) => $q->orderBy('id')])
            ->first();

        $data = [
            'export_metadata' => [
                'application' => 'NightLifeBD',
                'exported_at' => now()->toIso8601String(),
                'format_version' => '1.1',
                'excluded_data' => [
                    'password_hashes_and_remember_tokens',
                    'trip_share_pin_hashes_and_secret_links',
                    'booking_qr_tokens_and_idempotency_keys',
                    'telegram_verification_tokens_and_chat_ids',
                    'raw_payment_gateway_payloads_and_audit_logs',
                ],
                'retention_policy' => [
                    'trip_pings_hours' => (int) config('nightlife.retention.trip_pings_hours', 72),
                    'sos_requests_hours' => (int) config('nightlife.retention.sos_requests_hours', 24),
                    'alert_deliveries_days' => (int) config('nightlife.retention.alert_deliveries_days', 90),
                    'event_notifications_days' => (int) config('nightlife.retention.event_notifications_days', 60),
                    'rejected_report_photos_days' => (int) config('nightlife.retention.rejected_report_photos_days', 30),
                ],
            ],
            'account' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'city' => $user->city,
                'gender' => $user->gender,
                'locale' => $user->locale,
                'trust_score' => $user->trust_score,
                'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                'created_at' => $user->created_at?->toIso8601String(),
            ],
            'owner_profile' => $ownerProfile ? [
                'business_name' => $ownerProfile->business_name,
                'phone' => $ownerProfile->phone,
                'trade_license_no' => $ownerProfile->trade_license_no,
                'business_address' => $ownerProfile->business_address,
                'verification_status' => $ownerProfile->verification_status,
                'reviewed_at' => $ownerProfile->reviewed_at?->toIso8601String(),
                'created_at' => $ownerProfile->created_at?->toIso8601String(),
            ] : null,
            'vendor_profile' => $vendorProfile ? [
                'id' => $vendorProfile->id,
                'stall_name' => $vendorProfile->stall_name,
                'vendor_type' => $vendorProfile->vendor_type,
                'phone' => $vendorProfile->phone,
                'service_area' => $vendorProfile->service_area,
                'description' => $vendorProfile->description,
                'verification_status' => $vendorProfile->verification_status,
                'is_live' => (bool) $vendorProfile->is_live,
                'prep_time_minutes' => (int) ($vendorProfile->prep_time_minutes ?? 10),
                'accepts_bangla_qr' => (bool) $vendorProfile->accepts_bangla_qr,
                'created_at' => $vendorProfile->created_at?->toIso8601String(),
                'menu_items' => $vendorProfile->menuItems->map(fn ($item) => [
                    'id' => $item->id,
                    'name' => $item->name,
                    'category' => $item->category,
                    'price_bdt' => (int) $item->price_bdt,
                    'is_available' => (bool) $item->is_available,
                ])->values()->all(),
                'deals' => $vendorProfile->deals->map(fn ($deal) => [
                    'id' => $deal->id,
                    'title' => $deal->title,
                    'discount_label' => $deal->discount_label,
                    'is_active' => (bool) $deal->is_active,
                    'starts_at' => $deal->starts_at?->toIso8601String(),
                    'ends_at' => $deal->ends_at?->toIso8601String(),
                ])->values()->all(),
                'event_booths' => $vendorProfile->booths->map(fn ($booth) => [
                    'id' => $booth->id,
                    'event_id' => $booth->event_id,
                    'event_title' => $booth->event?->title,
                    'booth_label' => $booth->booth_label,
                    'fee_bdt' => (int) $booth->fee_bdt,
                    'currency' => $booth->currency,
                    'payment_status' => $booth->payment_status,
                    'status' => $booth->status,
                    'paid_at' => $booth->paid_at?->toIso8601String(),
                ])->values()->all(),
                'pickup_orders_received' => $vendorProfile->pickupOrders->map(fn ($order) => [
                    'token_code' => $order->token_code,
                    'total_bdt' => (int) $order->total_bdt,
                    'payment_method' => $order->payment_method,
                    'status' => $order->status,
                    'created_at' => $order->created_at?->toIso8601String(),
                ])->values()->all(),
            ] : null,
            'vendor_pickup_orders_placed' => VendorPickupOrder::query()
                ->where('user_id', $user->id)
                ->orderBy('id')
                ->get(['id', 'vendor_profile_id', 'token_code', 'total_bdt', 'payment_method', 'status', 'created_at'])
                ->map(fn ($order) => [
                    'token_code' => $order->token_code,
                    'vendor_profile_id' => $order->vendor_profile_id,
                    'total_bdt' => (int) $order->total_bdt,
                    'payment_method' => $order->payment_method,
                    'status' => $order->status,
                    'created_at' => $order->created_at?->toIso8601String(),
                ])
                ->toArray(),
            'emergency_contacts' => $user->emergencyContacts()
                ->get(['name', 'phone', 'relation', 'email', 'verification_status', 'created_at'])
                ->toArray(),
            'reports' => $user->reports()->with('venue:id,name')->withCount('photos')->get()->map(fn ($r) => [
                'id' => $r->id,
                'venue' => $r->venue?->name,
                'kind' => $r->kind,
                'body' => $r->body,
                'category' => $r->category,
                'severity' => $r->severity,
                'rating' => $r->rating,
                'status' => $r->status,
                'is_anonymous' => (bool) $r->is_anonymous,
                'photos_count' => (int) $r->photos_count,
                'incident_time' => $r->incident_time?->toIso8601String(),
                'created_at' => $r->created_at?->toIso8601String(),
            ])->toArray(),
            'trips' => $user->trips()->withCount('pings')->get()->map(fn ($t) => [
                'id' => $t->id,
                'kind' => $t->kind,
                'destination' => $t->destination,
                'vehicle_plate' => $t->vehicle_plate,
                'expires_at' => $t->expires_at?->toIso8601String(),
                'ended_at' => $t->ended_at?->toIso8601String(),
                'total_pings' => $t->pings_count,
                'created_at' => $t->created_at?->toIso8601String(),
            ])->toArray(),
            'safety_timers' => $user->safetyTimers()->orderBy('id')->get()->map(fn ($timer) => [
                'id' => $timer->id,
                'note' => $timer->note,
                'due_at' => $timer->due_at?->toIso8601String(),
                'confirmed_at' => $timer->confirmed_at?->toIso8601String(),
                'alerted_at' => $timer->alerted_at?->toIso8601String(),
                'created_at' => $timer->created_at?->toIso8601String(),
            ])->toArray(),
            'event_bookings' => $user->eventBookings()->with('event:id,title')->orderBy('id')->get()->map(fn ($b) => [
                'booking_reference' => $b->booking_reference,
                'event_id' => $b->event_id,
                'event_title' => $b->event?->title,
                'quantity' => (int) $b->quantity,
                'unit_price' => (string) $b->unit_price,
                'total_price' => (string) $b->total_price,
                'currency' => $b->currency,
                'payment_method' => $b->payment_method,
                'payment_status' => $b->payment_status,
                'status' => $b->status,
                'checked_in_at' => $b->checked_in_at?->toIso8601String(),
                'refunded_at' => $b->refunded_at?->toIso8601String(),
                'created_at' => $b->created_at?->toIso8601String(),
            ])->toArray(),
            'favorite_venues' => $user->favoriteVenues()->orderBy('venues.id')->get(['venues.id', 'venues.name', 'venues.area'])->map(fn ($v) => [
                'id' => $v->id,
                'name' => $v->name,
                'area' => $v->area,
                'favorited_at' => $v->pivot?->created_at?->toIso8601String(),
            ])->toArray(),
            'event_notifications' => $user->eventNotifications()->orderBy('id')->get()->map(fn ($n) => [
                'id' => $n->id,
                'event_id' => $n->event_id,
                'title' => $n->title,
                'message' => $n->message,
                'is_read' => (bool) $n->is_read,
                'created_at' => $n->created_at?->toIso8601String(),
            ])->toArray(),
            'venue_claims' => VenueClaim::query()->where('user_id', $user->id)->with('venue:id,name')->orderBy('id')->get()->map(fn ($c) => [
                'id' => $c->id,
                'venue_id' => $c->venue_id,
                'venue_name' => $c->venue?->name,
                'phone' => $c->phone,
                'email' => $c->email,
                'note' => $c->note,
                'status' => $c->status,
                'reviewed_at' => $c->reviewed_at?->toIso8601String(),
                'created_at' => $c->created_at?->toIso8601String(),
            ])->toArray(),
            'report_flags' => ReportFlag::query()->where('user_id', $user->id)->orderBy('id')->get()->map(fn ($f) => [
                'id' => $f->id,
                'report_id' => $f->report_id,
                'reason' => $f->reason,
                'details' => $f->details,
                'status' => $f->status,
                'created_at' => $f->created_at?->toIso8601String(),
            ])->toArray(),
            'report_appeals' => ReportAppeal::query()->where('user_id', $user->id)->orderBy('id')->get()->map(fn ($a) => [
                'id' => $a->id,
                'report_id' => $a->report_id,
                'reason' => $a->reason,
                'status' => $a->status,
                'reviewed_at' => $a->reviewed_at?->toIso8601String(),
                'created_at' => $a->created_at?->toIso8601String(),
            ])->toArray(),
            'sos_requests' => SosRequest::query()->where('user_id', $user->id)->orderBy('id')->get()->map(fn ($s) => [
                'id' => $s->id,
                'request_id' => $s->request_id,
                'status' => $s->status,
                'summary' => $s->summary,
                'expires_at' => $s->expires_at?->toIso8601String(),
                'created_at' => $s->created_at?->toIso8601String(),
            ])->toArray(),
        ];

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $sections = array_keys($data);
        unset($data);

        $tempPath = sprintf('private_exports/%d/%s.json', $user->id, Str::uuid());

        $privateDisk = Storage::disk(config('filesystems.disks.private_uploads.driver') === 's3' ? 'private_uploads' : 'local');

        try {
            $privateDisk->put($tempPath, $json);
        } finally {
            $privateDisk->delete($tempPath);
        }

        AuditLog::record($user->id, 'user.data_exported', [
            'sections' => $sections,
            'reauthenticated' => $requireReauth,
        ]);

        $filename = sprintf('nightlifebd-data-export-%s.json', now()->format('Y-m-d-His'));

        return response($json, 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0, private',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
