<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\OtpRequest;
use App\Http\Requests\Auth\VerifyOtpRequest;
use App\Models\OtpCode;
use App\Models\User;
use App\Services\MeliPayamak;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class MobileVerificationController extends Controller
{
    public static function cacheKey(string $mobile): string
    {
        return 'admin.mobile.verified.'.$mobile;
    }

    public function send(OtpRequest $request): JsonResponse
    {
        $mobile = $request->string('mobile')->toString();

        $existing = User::query()->where('mobile', $mobile)->first();
        if ($existing?->blocksNewMemberRegistration()) {
            return response()->json([
                'message' => 'این موبایل قبلاً ثبت شده است.',
                'errors' => ['mobile' => ['این موبایل قبلاً ثبت شده است.']],
            ], 422);
        }

        $code = OtpCode::issue($mobile);

        try {
            app(MeliPayamak::class)->sendOtp($mobile, $code);
        } catch (Throwable $exception) {
            OtpCode::query()
                ->where('mobile', $mobile)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);

            Log::channel('otp')->error('Admin OTP SMS failed', [
                'mobile' => $mobile,
                'actor_id' => $request->user()?->id,
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'message' => 'ارسال پیامک ناموفق بود. دوباره تلاش کنید.',
            ], 502);
        }

        Log::channel('otp')->info('Admin OTP issued for new user', [
            'mobile' => $mobile,
            'actor_id' => $request->user()?->id,
        ]);

        $payload = [
            'message' => 'کد تایید ارسال شد.',
            'expires_in' => (int) config('registration.otp_ttl_seconds'),
            'resend_in' => (int) config('registration.otp_resend_seconds'),
        ];

        if (app()->environment('local', 'testing')) {
            $payload['debug_code'] = $code;
        }

        return response()->json($payload);
    }

    public function confirm(VerifyOtpRequest $request): JsonResponse
    {
        $mobile = $request->string('mobile')->toString();
        $code = $request->string('code')->toString();

        $existing = User::query()->where('mobile', $mobile)->first();
        if ($existing?->blocksNewMemberRegistration()) {
            return response()->json([
                'message' => 'این موبایل قبلاً ثبت شده است.',
                'errors' => ['mobile' => ['این موبایل قبلاً ثبت شده است.']],
            ], 422);
        }

        if (! OtpCode::consume($mobile, $code)) {
            return response()->json([
                'message' => 'کد تایید نادرست یا منقضی شده است.',
                'errors' => ['code' => ['کد تایید نادرست یا منقضی شده است.']],
            ], 422);
        }

        Cache::put(self::cacheKey($mobile), true, now()->addMinutes(30));

        Log::channel('admin')->info('Admin verified mobile for new user', [
            'mobile' => $mobile,
            'actor_id' => $request->user()?->id,
        ]);

        return response()->json([
            'message' => 'شماره موبایل تایید شد.',
            'mobile' => $mobile,
            'verified' => true,
        ]);
    }
}
