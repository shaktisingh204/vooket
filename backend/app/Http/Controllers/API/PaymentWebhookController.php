<?php

namespace App\Http\Controllers\API;

use App\Services\PaymentService;
use App\Services\RefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PaymentWebhookController extends BaseController
{
    public function __construct(
        private PaymentService $paymentService,
        private RefundService $refundService,
    ) {}

    public function razorpay(Request $request): JsonResponse
    {
        $signature = (string) $request->header('X-Razorpay-Signature', '');

        if ($signature === '') {
            throw new HttpException(400, 'Missing signature header');
        }

        $gateway = $this->paymentService->gateway();

        if (! $gateway->verifyWebhookSignature($request->getContent(), $signature)) {
            throw new HttpException(401, 'Invalid webhook signature');
        }

        $payload = json_decode($request->getContent(), true);

        if (! is_array($payload)) {
            throw new HttpException(400, 'Invalid webhook payload');
        }

        $this->paymentService->processWebhookEvent(
            $gateway,
            'razorpay',
            $payload,
            $request->ip(),
            $request->userAgent()
        );

        $this->handleRefundEvent($payload);

        return response()->json(['status' => 'ok']);
    }

    /**
     * Razorpay refund.processed / refund.failed: finalise or fail the local
     * refund. Idempotent, so replayed deliveries are harmless.
     *
     * @param  array<string, mixed>  $payload
     */
    private function handleRefundEvent(array $payload): void
    {
        $event = (string) ($payload['event'] ?? '');

        if (! in_array($event, ['refund.processed', 'refund.failed'], true)) {
            return;
        }

        $entity = $payload['payload']['refund']['entity'] ?? null;

        if (is_array($entity)) {
            $this->refundService->applyGatewayRefundEvent($event, $entity);
        }
    }
}
