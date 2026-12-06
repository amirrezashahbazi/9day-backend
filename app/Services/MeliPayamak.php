<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class MeliPayamak
{
    /**
     * Send the code that was just issued. The pattern text lives in the
     * MeliPayamak panel; args only fills its single placeholder.
     */
    public function sendOtp(string $mobile, string $code): string
    {
        $token = (string) config('services.melipayamak.token');
        $bodyId = (int) config('services.melipayamak.body_id');
        if ($token === '' || $bodyId === 0) {
            throw new RuntimeException('تنظیمات ملی‌پیامک کامل نیست.');
        }

        $url = rtrim((string) config('services.melipayamak.url'), '/').'/'.$token;

        $response = Http::acceptJson()
            ->asJson()
            ->connectTimeout(8)
            ->timeout(15)
            ->post($url, [
                'bodyId' => $bodyId,
                'to' => $mobile,
                'args' => [$code],
            ]);

        $body = $response->body();

        Log::channel('otp')->info('MeliPayamak response', [
            'mobile' => $mobile,
            'status' => $response->status(),
            'body' => $body,
        ]);

        if (! $response->successful() || ! $this->accepted($body)) {
            throw new RuntimeException('ملی‌پیامک کد را نپذیرفت.');
        }

        return $body;
    }

    /**
     * A long numeric recId means the provider accepted the message.
     * A short number is an error code.
     */
    private function accepted(string $body): bool
    {
        $trim = trim($body);
        $decoded = json_decode($trim);

        $candidates = [$trim];
        if (is_scalar($decoded)) {
            $candidates[] = (string) $decoded;
        } elseif (is_object($decoded)) {
            foreach (['recId', 'recid', 'value'] as $key) {
                if (isset($decoded->{$key}) && is_scalar($decoded->{$key})) {
                    $candidates[] = (string) $decoded->{$key};
                }
            }
        }

        foreach ($candidates as $value) {
            if (preg_match('/^\d{10,}$/', trim($value)) === 1) {
                return true;
            }
        }

        return false;
    }
}
