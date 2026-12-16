<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Traffic\TrafficAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TrafficController extends Controller
{
    public function show(Request $request, TrafficAnalyticsService $analytics): JsonResponse
    {
        $period = (string) $request->query('period', config('traffic.default_period', '24h'));
        $periods = config('traffic.periods', []);

        if (! is_array($periods) || ! isset($periods[$period])) {
            return response()->json([
                'message' => 'Periode trafik tidak valid.',
            ], 422);
        }

        return response()
            ->json($analytics->get($period))
            ->header('Cache-Control', 'no-store, private');
    }
}
