<?php

namespace App\Http\Middleware;

use App\Support\GateDisplayAccount;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RejectGateDisplayFromAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (GateDisplayAccount::matches($request->user())) {
            return response()->json([
                'message' => 'این حساب فقط به مانیتور تردد دسترسی دارد.',
            ], 403);
        }

        return $next($request);
    }
}
