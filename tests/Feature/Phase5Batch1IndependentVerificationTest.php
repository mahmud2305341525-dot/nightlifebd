<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\User;
use App\Models\Venue;
use App\Models\VenueClaim;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Phase5Batch1IndependentVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_stored_xss_multiple_payload_variants_are_neutralized_across_venue_and_planner_views(): void
    {
        $payloads = [
            'Venue <script>alert(1)</script>',
            'Club <img src=x onerror=alert(1)>',
            'Rooftop <svg onload=confirm(document.cookie)>',
            'Lounge </script><script>fetch("/evil")</script>',
            'Cafe " onmouseover="alert(1)" x="',
        ];

        foreach ($payloads as $idx => $name) {
            $venue = $this->makeVenue([
                'name' => $name,
                'area' => 'Banani',
                'category' => 'cafe',
                'status' => 'approved',
                'is_restricted' => false,
                'lat' => 23.79 + ($idx * 0.001),
                'lng' => 90.40 + ($idx * 0.001),
            ]);

            $showRes = $this->get(route('venues.show', $venue));
            $showRes->assertOk();
            $showRes->assertDontSee('<script>alert(1)</script>', false);
            $showRes->assertDontSee('<img src=x onerror=alert(1)>', false);
            $showRes->assertDontSee('<svg onload=confirm(document.cookie)>', false);
            $showRes->assertDontSee('</script><script>fetch("/evil")</script>', false);
            $showRes->assertDontSee('" onmouseover="alert(1)"', false);
            $showRes->assertSee('NL.popupText(', false);
        }

        // Planner view uses @json($stopsData) (escapes </script>) + NL.popupText()
        $plannerRes = $this->post(route('planner.generate'), [
            'area' => 'Banani',
            'group' => 2,
            'budget' => 5000,
            'hour' => 20,
        ]);
        $plannerRes->assertOk();
        $plannerRes->assertDontSee('</script><script>fetch', false);
        $plannerRes->assertDontSee('<img src=x onerror=alert(1)>', false);
        $plannerRes->assertDontSee('json_encode($stopsData)', false);
    }

    public function test_safety_admin_cannot_self_approve_reject_super_admin_owners_or_reapprove_banned_claims(): void
    {
        Role::findOrCreate('venue_partner');
        $safetyAdmin = $this->userWithRole('safety_admin');
        $safetyAdmin->ownerProfile()->create([
            'business_name' => 'Safety Mod Own Spot',
            'phone' => '+8801710000001',
            'verification_status' => 'pending',
        ]);

        $superAdmin = $this->userWithRole('super_admin');
        $superAdmin->assignRole('venue_partner');
        $superAdmin->ownerProfile()->create([
            'business_name' => 'Super Admin Spot',
            'phone' => '+8801710000002',
            'verification_status' => 'approved',
        ]);

        // Self-approval & self-rejection blocked for safety_admin
        $this->actingAs($safetyAdmin)
            ->post(route('admin.owners.approve', $safetyAdmin))
            ->assertForbidden();
        $this->assertSame('pending', $safetyAdmin->ownerProfile->fresh()->verification_status);

        $this->actingAs($safetyAdmin)
            ->post(route('admin.owners.reject', $safetyAdmin), ['reason' => 'Self reject'])
            ->assertForbidden();

        // safety_admin cannot reject or modify a super_admin's owner profile
        $this->actingAs($safetyAdmin)
            ->post(route('admin.owners.reject', $superAdmin), ['reason' => 'Attempted downgrade'])
            ->assertForbidden();
        $this->assertTrue($superAdmin->fresh()->hasRole('venue_partner'));
        $this->assertSame('approved', $superAdmin->ownerProfile->fresh()->verification_status);

        // Suspended/banned owner cannot be re-approved via owners.approve or stale venue claim
        $bannedOwner = $this->userWithRole('user', ['is_banned' => true]);
        $bannedOwner->ownerProfile()->create([
            'business_name' => 'Banned Biz',
            'phone' => '+8801710000003',
            'verification_status' => 'suspended',
        ]);

        $this->actingAs($safetyAdmin)
            ->post(route('admin.owners.approve', $bannedOwner))
            ->assertStatus(422);
        $this->assertFalse($bannedOwner->fresh()->hasRole('venue_partner'));

        $venue = $this->makeVenue();
        $claim = VenueClaim::create([
            'venue_id' => $venue->id,
            'user_id' => $bannedOwner->id,
            'evidence_path' => 'venue_claims/test.pdf',
            'status' => 'pending',
        ]);

        $this->actingAs($safetyAdmin)
            ->post(route('admin.venue-claims.approve', $claim))
            ->assertStatus(422);
        $this->assertFalse($bannedOwner->fresh()->hasRole('venue_partner'));

        // Approved claim cannot subsequently be rejected retroactively
        $validClaimant = $this->userWithRole('user');
        $validClaim = VenueClaim::create([
            'venue_id' => $venue->id,
            'user_id' => $validClaimant->id,
            'evidence_path' => 'venue_claims/valid.pdf',
            'status' => 'pending',
        ]);
        $this->actingAs($safetyAdmin)->post(route('admin.venue-claims.approve', $validClaim))->assertRedirect();
        $this->actingAs($safetyAdmin)->post(route('admin.venue-claims.reject', $validClaim))->assertStatus(422);
        $this->assertSame('approved', $validClaim->fresh()->status);
    }

    public function test_concurrent_style_super_admin_demotion_race_always_leaves_one_active_super_admin(): void
    {
        $adminA = $this->userWithRole('super_admin');
        $adminB = $this->userWithRole('super_admin');

        // Request 1: Admin A demotes Admin B (succeeds while Admin A remains active)
        $this->actingAs($adminA)
            ->patch(route('admin.users.update', $adminB), ['role' => 'user'])
            ->assertRedirect();

        $this->assertFalse($adminB->fresh()->hasRole('super_admin'));
        $this->assertTrue($adminA->fresh()->hasRole('super_admin'));

        // Request 2 (simulated in-flight Admin B instance whose role was just committed away) attempts to demote Admin A
        $this->actingAs($adminB->fresh())
            ->patch(route('admin.users.update', $adminA), ['role' => 'user'])
            ->assertForbidden();

        // Even with a fresh super_admin actor in DB if only Admin A were active before commit, actor+target lock blocks leaving 0 active admins
        $this->assertSame(1, User::role('super_admin')->where('is_banned', false)->count());
        $this->assertTrue($adminA->fresh()->hasRole('super_admin'));
    }

    public function test_existing_partner_session_loses_access_immediately_after_rejection_or_suspension(): void
    {
        $admin = $this->userWithRole('safety_admin');
        $partner = $this->userWithRole('venue_partner');
        $approvedVenue = $this->makeVenue(['owner_id' => $partner->id, 'status' => 'approved']);
        $pendingVenue = $this->makeVenue(['owner_id' => $partner->id, 'status' => 'pending']);

        // Partner can access dashboard and submit event on approved venue initially
        $this->actingAs($partner)->get(route('partner.dashboard'))->assertOk();

        // Horizontal isolation: organizer/partner cannot submit events for another owner's approved venue
        $otherPartner = $this->userWithRole('venue_partner');
        $otherVenue = $this->makeVenue(['owner_id' => $otherPartner->id, 'status' => 'approved']);
        $this->actingAs($partner)->post(route('partner.events.store'), [
            'title' => 'Hijacked Venue Event',
            'category' => 'concert',
            'venue_id' => $otherVenue->id,
            'address' => 'Banani',
            'starts_at' => now()->addDays(4)->toDateTimeString(),
            'ends_at' => now()->addDays(4)->addHours(2)->toDateTimeString(),
            'description' => 'Must reject cross-owner event.',
        ])->assertSessionHasErrors('venue_id');

        // Cannot submit reply on pending venue or unverified report
        $unverifiedReport = Report::create([
            'user_id' => $partner->id,
            'venue_id' => $approvedVenue->id,
            'kind' => 'incident',
            'body' => 'Unverified incident text for reply check',
            'incident_time' => now(),
            'status' => 'pending',
        ]);
        $this->actingAs($partner)->post(route('partner.responses.store', $unverifiedReport), [
            'response' => 'We are investigating this report.',
        ])->assertForbidden();

        $verifiedOnPending = Report::create([
            'user_id' => $partner->id,
            'venue_id' => $pendingVenue->id,
            'kind' => 'incident',
            'body' => 'Report on pending venue',
            'incident_time' => now(),
            'status' => 'verified',
        ]);
        $this->actingAs($partner)->post(route('partner.responses.store', $verifiedOnPending), [
            'response' => 'We are investigating this report.',
        ])->assertNotFound();

        // Admin rejects partner -> even using the pre-existing session/user, partner endpoints fail with 403 immediately
        $this->actingAs($admin)->post(route('admin.owners.reject', $partner), ['reason' => 'License expired'])->assertRedirect();
        $this->actingAs($partner)->get(route('partner.dashboard'))->assertForbidden();
        $this->actingAs($partner)->get(route('partner.events.create'))->assertForbidden();
        $this->actingAs($partner)->post(route('partner.venues.store'), [
            'name' => 'Blocked After Reject', 'category' => 'cafe', 'area' => 'Banani', 'price_tier' => 2,
            'lat' => 23.79, 'lng' => 90.40, 'lighting' => 3,
        ])->assertForbidden();

        // Re-approve, insert an active DB session, then suspend -> session row is wiped and access is denied
        $this->actingAs($admin)->post(route('admin.owners.approve', $partner))->assertRedirect();
        DB::table('sessions')->insert([
            'id' => 'partner-active-sess',
            'user_id' => $partner->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'payload' => base64_encode('active'),
            'last_activity' => now()->timestamp,
        ]);
        $oldRemember = $partner->remember_token;

        $this->actingAs($admin)->post(route('admin.owners.suspend', $partner), ['reason' => 'Fraudulent activity'])->assertRedirect();
        $this->assertDatabaseMissing('sessions', ['id' => 'partner-active-sess']);
        $this->assertNotSame($oldRemember, $partner->fresh()->remember_token);
        $this->actingAs($partner)->get(route('partner.dashboard'))->assertForbidden();
    }

    public function test_production_demo_isolation_cannot_be_bypassed_via_headers_debug_or_csrf_omission(): void
    {
        config([
            'nightlife.demo_enabled' => true,
            'app.debug' => true,
        ]);

        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $admin = $this->userWithRole('super_admin');
            $guestHeaders = ['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '10.0.0.1'];

            // Even unauthenticated requests without CSRF must receive 404 (not 302/419/403)
            $this->withHeaders($guestHeaders)->get('/demo')->assertNotFound();
            $this->withHeaders($guestHeaders)->post('/demo/switch/admin')->assertNotFound();
            $this->actingAs($admin)->withHeaders($guestHeaders)->post('/demo/switch/user')->assertNotFound();
            $this->actingAs($admin)->post('/demo/reset')->assertNotFound();
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_session_fixation_is_mitigated_via_regeneration_on_login_and_demo_switch(): void
    {
        config(['nightlife.demo_enabled' => true]);

        $citizen = $this->userWithRole('user', ['email' => 'user@test.com']);
        $safety = $this->userWithRole('safety_admin', ['email' => 'safety@test.com']);
        $super = $this->userWithRole('super_admin', ['email' => 'admin@test.com']);

        // Normal login rotates session ID
        $this->get('/login')->assertOk();
        $preLoginId = session()->getId();
        $this->post('/login', [
            'email' => $citizen->email,
            'password' => 'password',
        ])->assertRedirect();
        $this->assertNotSame($preLoginId, session()->getId());

        // Demo switch rotates session ID while safety_admin remains barred from switching to admin
        $this->actingAs($safety);
        $preSwitchId = session()->getId();
        $this->post('/demo/switch/admin')->assertForbidden();
        $this->assertAuthenticatedAs($safety);

        $this->actingAs($super);
        $preSuperSwitchId = session()->getId();
        $this->post('/demo/switch/user')->assertRedirect();
        $this->assertAuthenticatedAs($citizen);
        $this->assertNotSame($preSuperSwitchId, session()->getId());
    }
}
