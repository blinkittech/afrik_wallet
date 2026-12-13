<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Middleware\Payments\Payouts\PayoutWebhookOrchestrator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** @deprecated Kept as a route-compatible alias for the shared Middleware webhook ingress. */
class CamPayBtcMobileMoneyWebhookController extends Controller
{
    public function __invoke(Request $request, PayoutWebhookOrchestrator $webhooks): JsonResponse
    {
        return $webhooks->handle($request, 'campay');
    }
}
