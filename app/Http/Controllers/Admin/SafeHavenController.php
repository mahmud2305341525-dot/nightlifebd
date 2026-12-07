<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\SafeHaven;
use App\Support\PublicCatalogCache;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SafeHavenController extends Controller
{
    public function index(): View
    {
        return view('admin.safe-havens', ['havens' => SafeHaven::latest()->paginate(25)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedPayload($request);

        DB::transaction(function () use ($request, $data) {
            $haven = SafeHaven::create($data);
            AuditLog::record($request->user()->id, 'safe_haven.created', ['safe_haven_id' => $haven->id]);
        });

        PublicCatalogCache::forgetHavens();
        PublicCatalogCache::forgetHeatmap();

        return back()->with('status', __('Safe haven created.'));
    }

    public function update(Request $request, SafeHaven $haven): RedirectResponse
    {
        $data = $this->validatedPayload($request);

        DB::transaction(function () use ($request, $haven, $data) {
            $haven->update($data);
            AuditLog::record($request->user()->id, 'safe_haven.updated', ['safe_haven_id' => $haven->id]);
        });

        PublicCatalogCache::forgetHavens();
        PublicCatalogCache::forgetHeatmap();

        return back()->with('status', __('Safe haven updated.'));
    }

    public function destroy(Request $request, SafeHaven $haven): RedirectResponse
    {
        DB::transaction(function () use ($request, $haven) {
            $havenId = $haven->id;
            $haven->delete();
            AuditLog::record($request->user()->id, 'safe_haven.deleted', ['safe_haven_id' => $havenId]);
        });

        PublicCatalogCache::forgetHavens();
        PublicCatalogCache::forgetHeatmap();

        return back()->with('status', __('Safe haven deleted.'));
    }

    /** @return array<string, mixed> */
    private function validatedPayload(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'string', 'max:20', Rule::in(SafeHaven::TYPES)],
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'phone' => ['nullable', 'string', 'max:30'],
            'source' => ['nullable', 'string', 'max:30'],
            'last_verified_at' => ['nullable', 'date'],
        ]);

        $data['source'] = filled($data['source'] ?? null)
            ? trim((string) $data['source'])
            : 'manual';

        return $data;
    }
}
