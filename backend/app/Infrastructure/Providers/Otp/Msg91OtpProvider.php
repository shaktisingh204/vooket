<?php

namespace App\Infrastructure\Providers\Otp;

use App\Infrastructure\Interfaces\SmsProviderInterface;
use App\Infrastructure\Providers\AbstractIntegrationProvider;
use App\Jobs\SyncOtpRequest;
use App\Support\PhoneNumber;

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

    public function send(string $phoneNumber, string $message, array $options = []): bool
    {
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
                'json' => [
                    'flow_id' => $options['flow_id'] ?? null,
                    'sender' => $this->cred('sender_id'),
                    'mobiles' => PhoneNumber::toProviderDigits($phoneNumber),
                    'VAR1' => $message,
                ],
            ]
        );
        $job->withCredentialsFrom('otp', ['headers.authkey' => 'auth_key']);

        dispatch($job);

        return true;
    }
}
