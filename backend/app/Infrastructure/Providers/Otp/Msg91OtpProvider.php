<?php

namespace App\Infrastructure\Providers\Otp;

use App\Infrastructure\Interfaces\SmsProviderInterface;
use App\Infrastructure\Providers\AbstractIntegrationProvider;
use App\Jobs\SyncOtpRequest;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Log;

/**
 * MSG91 v5 OTP + SMS provider. Sends are queued through SyncOtpRequest which
 * applies per-phone rate limiting and auto-retries. The auth key is resolved
 * when the job runs and is never serialised into the queue payload.
 */
class Msg91OtpProvider extends AbstractIntegrationProvider implements SmsProviderInterface
{
    protected string $baseUrl = 'https://control.msg91.com';

    public function sendOtp(string $phoneNumber, string $otp): bool
    {
        $job = new SyncOtpRequest(
            'msg91',
            [$phoneNumber],
            $otp,
            60,
            [
                'url' => "{$this->baseUrl}/api/v5/otp",
                'method' => 'POST',
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ],
                'json' => [
                    'mobile' => PhoneNumber::toProviderDigits($phoneNumber),
                    'otp' => $otp,
                    'template_id' => $this->cred('otp_template_id'),
                    'otp_expiry' => 10,
                ],
            ]
        );
        $job->withCredentialsFrom('otp', ['json.authkey' => 'auth_key']);

        dispatch($job);

        return true;
    }

    /**
     * Send a transactional SMS through an MSG91 flow.
     *
     * Options: flow_id (explicit flow id), flow (name of the otp credential
     * that holds the flow id, e.g. delivery_otp_flow_id), variables (named
     * template variables, sent alongside VAR1 = the rendered message).
     * Without a flow id MSG91 rejects the request, so nothing is queued and
     * false is returned.
     */
    public function send(string $phoneNumber, string $message, array $options = []): bool
    {
        $flowId = $options['flow_id']
            ?? (isset($options['flow']) ? $this->cred((string) $options['flow']) : null);

        if (! is_string($flowId) || trim($flowId) === '') {
            Log::warning('msg91.sms_flow_not_configured', ['flow' => $options['flow'] ?? null]);

            return false;
        }

        $variables = [];
        foreach ((array) ($options['variables'] ?? []) as $name => $value) {
            if (is_string($name) && is_scalar($value)) {
                $variables[$name] = (string) $value;
            }
        }

        $job = new SyncOtpRequest(
            'msg91',
            [$phoneNumber],
            '',
            60,
            [
                'url' => "{$this->baseUrl}/api/v5/flow/",
                'method' => 'POST',
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ],
                'json' => array_merge($variables, [
                    'flow_id' => $flowId,
                    'sender' => $this->cred('sender_id'),
                    'mobiles' => PhoneNumber::toProviderDigits($phoneNumber),
                    'VAR1' => $message,
                ]),
            ]
        );
        $job->withCredentialsFrom('otp', ['headers.authkey' => 'auth_key']);

        dispatch($job);

        return true;
    }
}
