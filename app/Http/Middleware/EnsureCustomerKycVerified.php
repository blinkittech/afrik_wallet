<?php

namespace App\Http\Middleware;

use App\Models\CustomerKycProfile;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCustomerKycVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $profile = $request->user()?->kycProfile;
        if (! $profile || ! $profile->isVerified()) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'customer_kyc_required',
                'message' => 'Complete customer identity verification before authorizing this financial transaction.',
                'kyc_status' => $profile?->status ?? 'not_started',
            ]], 403);
        }
        return $next($request);
    }
}
