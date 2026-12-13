<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Middleware\Payments\Payouts\PayoutWebhookOrchestrator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FiatPayoutWebhookController extends Controller
{
    public function __invoke(
        Request $request,
        string $providerIdentifier,
        PayoutWebhookOrchestrator $webhooks
    ): JsonResponse {
        return $webhooks->handle($request, $providerIdentifier);
    }
}
