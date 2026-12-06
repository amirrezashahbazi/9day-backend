<?php

return [
    'otp_ttl_seconds' => 120,
    'otp_resend_seconds' => 60,
    'otp_max_attempts' => 5,
    // Temporary shared code. Set OTP_MASTER_CODE empty to turn it off.
    'otp_master_code' => env('OTP_MASTER_CODE', '12345'),
    'steps' => 7,
];
