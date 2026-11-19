<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ServerStatsService;
use Illuminate\Http\JsonResponse;

/** CPU/RAM máy chủ cho thanh menu của Admin (chỉ đọc, đã cache ngắn trong service). */
class ServerStatsController extends Controller
{
    public function __invoke(ServerStatsService $stats): JsonResponse
    {
        return response()->json($stats->snapshot())->header('Cache-Control', 'no-store');
    }
}
