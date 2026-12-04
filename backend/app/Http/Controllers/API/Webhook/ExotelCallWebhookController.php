<?php

namespace App\Http\Controllers\API\Webhook;

use App\Http\Controllers\API\BaseController;
use App\Models\MaskedCallSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * R4-11: receives Exotel StatusCallback deliveries and updates the matching
 * {@see MaskedCallSession} row (status / ended_at / duration_seconds). The
 * signing key is shared out-of-band and compared with a timing-safe hash
 * equal so the endpoint is safe to leave unauthenticated.
 */
class ExotelCallWebhookController extends BaseController
{
    public function handle(Request $request): JsonResponse
    {
        $this->verifySignature($request);

        $callSid = (string) ($request->input('CallSid', $request->input('call_sid', '')));

        if ($callSid === '') {
            throw new HttpException(400, 'Missing CallSid');
        }

        $session = MaskedCallSession::query()
            ->where('provider_session_id', $callSid)
            ->first();

        if ($session === null) {
            // Unknown CallSid: Exotel may retry; respond 404 so retries
            // eventually stop without surfacing an exception.
            return $this->error('Unknown CallSid', null, 404);
        }

        $providerStatus = strtolower((string) $request->input(
            'Status',
            $request->input('CallStatus', $request->input('call_status', ''))
        ));

        $session->status = $this->mapStatus($providerStatus, $session->status);

        $duration = $request->input('DialCallDuration', $request->input('ConversationDuration'));
        if (is_numeric($duration)) {
            $session->duration_seconds = (int) $duration;
        }

        $endedAt = $request->input('EndTime', $request->input('end_time'));
        if (is_string($endedAt) && $endedAt !== '') {
            try {
                $session->ended_at = Carbon::parse($endedAt);
            } catch (\Throwable $e) {
                $session->ended_at = now();
            }
        } elseif (in_array($session->status, [MaskedCallSession::STATUS_COMPLETED, MaskedCallSession::STATUS_FAILED], true)) {
            $session->ended_at = $session->ended_at ?? now();
        }

        $session->save();

        return $this->success(['status' => $session->status]);
    }

    /**
     * Verify the Exotel signature header. The signing key is configured
     * out-of-band; a missing key in production is a 500 (the webhook is not
     * safe to accept without it), but in local/CI we fall back to a shared
     * secret header match so tests can exercise the handler.
     */
    private function verifySignature(Request $request): void
    {
        $expected = (string) config('exotel.webhook_signing_key', '');

        if ($expected === '') {
            // No signing key configured: refuse the request so we never
            // silently accept unverified provider traffic in production.
            throw new HttpException(503, 'Exotel webhook signing key is not configured.');
        }

        $provided = (string) $request->header(
            'X-Exotel-Signature',
            (string) $request->header('X-Signature', '')
        );

        if (! hash_equals($expected, $provided)) {
            throw new HttpException(401, 'Invalid Exotel signature.');
        }
    }

    private function mapStatus(string $providerStatus, ?string $current): string
    {
        return match ($providerStatus) {
            'in-progress', 'in_progress', 'answered', 'connected' => MaskedCallSession::STATUS_CONNECTED,
            'completed', 'complete' => MaskedCallSession::STATUS_COMPLETED,
            'failed', 'busy', 'no-answer', 'no_answer', 'canceled', 'cancelled' => MaskedCallSession::STATUS_FAILED,
            default => $current ?: MaskedCallSession::STATUS_INITIATED,
        };
    }
}
