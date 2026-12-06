<?php

namespace App\Http\Controllers;

use App\Services\LiveEnvironmentService;
use App\Services\MrtScheduleService;
use App\Services\NightPlannerService;
use App\Support\PublicCatalogCache;
use Illuminate\Http\Request;

class PlannerController extends Controller
{
    public function index(LiveEnvironmentService $environment, MrtScheduleService $mrt)
    {
        return view('planner.index', [
            'areas' => PublicCatalogCache::venueAreas(),
            'result' => null,
            'environment' => $environment->dhakaSnapshot(),
            'mrt' => $mrt->status(),
        ]);
    }

    public function generate(Request $request, NightPlannerService $planner, MrtScheduleService $mrt)
    {
        $d = $request->validate([
            'text' => ['nullable', 'string', 'max:500'],
            'budget' => ['nullable', 'integer', 'min:100', 'max:1000000'],
            'group' => ['nullable', 'integer', 'between:1,20'],
            'area' => ['nullable', 'string', 'max:60'],
            'hour' => ['nullable', 'integer', 'between:0,23'],
        ]);
        $result = $planner->plan([
            'text' => $d['text'] ?? '',
            'budget' => $d['budget'] ?? null,
            'group' => $d['group'] ?? null,
            'area' => $d['area'] ?? null,
            'hour' => isset($d['hour']) ? (int) $d['hour'] : null,
        ], (bool) $request->user()?->is_adult_confirmed);

        return view('planner.index', [
            'areas' => PublicCatalogCache::venueAreas(),
            'result' => $result,
            'environment' => $result['environment'] ?? null,
            'mrt' => $mrt->status(),
        ]);
    }
}
