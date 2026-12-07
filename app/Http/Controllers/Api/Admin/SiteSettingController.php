<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateSiteSettingsRequest;
use App\Models\AppSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;

class SiteSettingController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $this->assertStaff($request);

        $payload = [
            'access_control_display_ms' => $this->displayMs(),
        ];

        if ($request->user()?->hasRole(UserRole::SuperAdmin)) {
            $payload['access_control_device_serial'] = AppSetting::getString('access_control_device_serial', 'AYSC01015467');
        }

        return response()->json($payload);
    }

    public function update(UpdateSiteSettingsRequest $request): JsonResponse
    {
        $superAdmin = (bool) $request->user()?->hasRole(UserRole::SuperAdmin);

        if ($superAdmin && $request->filled('access_control_device_serial')) {
            AppSetting::putValue(
                'access_control_device_serial',
                $request->string('access_control_device_serial')->toString(),
            );
        }

        $ms = min(10000, max(200, (int) $request->integer('access_control_display_ms')));
        AppSetting::putValue('access_control_display_ms', (string) $ms);

        Cache::flush();
        Artisan::call('optimize:clear');
        Artisan::call('optimize');

        $payload = [
            'message' => 'تنظیمات سایت ذخیره شد.',
            'access_control_display_ms' => $this->displayMs(),
        ];
        if ($superAdmin) {
            $payload['access_control_device_serial'] = AppSetting::getString('access_control_device_serial');
        }

        return response()->json($payload);
    }

    private function assertStaff(Request $request): void
    {
        $user = $request->user();
        if (! $user?->hasRole(UserRole::SuperAdmin) && ! $user?->hasRole(UserRole::Admin)) {
            abort(403, 'به این بخش دسترسی ندارید.');
        }
    }

    private function displayMs(): int
    {
        $raw = AppSetting::query()->where('key', 'access_control_display_ms')->value('value');
        if ($raw === null) {
            return 1000;
        }

        return min(10000, max(200, (int) $raw));
    }
}
