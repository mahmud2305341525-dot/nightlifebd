<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\SafeHaven;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class SafeHavenController extends Controller
{
    public function index(): View
    {
        return view('admin.safe-havens', ['havens' => SafeHaven::latest()->paginate(25)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'type' => ['required', 'string', 'max:30'],
            'address' => ['required', 'string', 'max:255'], 'lat' => ['required', 'numeric'],
            'lng' => ['required', 'numeric'], 'phone' => ['nullable', 'string', 'max:30'],
            'source' => ['nullable', 'string', 'max:255'], 'last_verified_at' => ['nullable', 'date'],
        ]);
        DB::transaction(function () use ($request, $data) {
            $haven = SafeHaven::create($data);
            AuditLog::record($request->user()->id, 'safe_haven.created', ['safe_haven_id' => $haven->id]);
        });

        return back()->with('status', __('Safe haven created.'));
    }

    public function update(Request $request, SafeHaven $haven): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'type' => ['required', 'string', 'max:30'],
            'address' => ['required', 'string', 'max:255'], 'lat' => ['required', 'numeric'],
            'lng' => ['required', 'numeric'], 'phone' => ['nullable', 'string', 'max:30'],
            'source' => ['nullable', 'string', 'max:255'], 'last_verified_at' => ['nullable', 'date'],
        ]);
        DB::transaction(function () use ($request, $haven, $data) {
            $haven->update($data);
            AuditLog::record($request->user()->id, 'safe_haven.updated', ['safe_haven_id' => $haven->id]);
        });

        return back()->with('status', __('Safe haven updated.'));
    }

    public function destroy(Request $request, SafeHaven $haven): RedirectResponse
    {
        DB::transaction(function () use ($request, $haven) {
            $haven->delete();
            AuditLog::record($request->user()->id, 'safe_haven.deleted', ['safe_haven_id' => $haven->id]);
        });

        return back()->with('status', __('Safe haven deleted.'));
    }
}
