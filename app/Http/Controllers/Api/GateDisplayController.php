<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Support\GateDisplayAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GateDisplayController extends Controller
{
    public function settings(Request $request): JsonResponse
    {
        if (! GateDisplayAccount::matches($request->user())) {
            return response()->json(['message' => 'دسترسی مجاز نیست.'], 403);
        }

        $raw = AppSetting::query()->where('key', 'access_control_display_ms')->value('value');
        $ms = is_numeric($raw) ? (int) $raw : 1000;

        return response()->json([
            'access_control_display_ms' => min(10000, max(200, $ms)),
        ]);
    }
}
