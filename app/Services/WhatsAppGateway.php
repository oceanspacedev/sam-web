<?php

namespace App\Services;

use Carbon\CarbonInterface;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Log;

/**
 * Sends WhatsApp text through WagHub, like gais-web, helpdesk-web, dnd-web and ontime-web.
 */
class WhatsAppGateway
{
    public const MESSAGES_PATH = '/api/v1/messages';

    public const PURPOSE_NOTIFICATION = 'notification';

    public const PURPOSE_OTP = 'otp';

    public function __construct(
        private readonly ?Client $client = null,
    ) {}

    /**
     * @param  CarbonInterface|null  $expiresAt  WagHub does not deliver the message after this time.
     * @param  string|null  $reference  the same for every attempt at one message, so a retry is not delivered twice
     */
    public function send(
        $phoneNumber,
        string $message,
        string $purpose = self::PURPOSE_NOTIFICATION,
        ?CarbonInterface $expiresAt = null,
        ?string $reference = null,
    ): bool {
        $target = $this->normalizeTarget($phoneNumber);

        if ($target === null) {
            Log::error('Gagal mengirim pesan WhatsApp: nomor tujuan kosong atau tidak valid.', [
                'receiver' => $phoneNumber,
            ]);

            return false;
        }

        $url = config('services.whatsapp_gateway.url');
        $token = config('services.whatsapp_gateway.token');

        if (! is_string($url) || trim($url) === '') {
            Log::error('WAG_URL tidak diatur di file .env');

            return false;
        }

        if (! is_string($token) || trim($token) === '') {
            Log::error('WAG_TOKEN tidak diatur di file .env');

            return false;
        }

        $payload = [
            'recipient' => [
                'type' => 'phone',
                'value' => $target,
            ],
            'message' => [
                'type' => 'text',
                'text' => $message,
            ],
            'purpose' => $purpose,
            'mode' => 'sync',
            'route_key' => 'default',
            'client_reference' => 'sam',
        ];

        if ($expiresAt !== null) {
            $payload['expires_at'] = $expiresAt->toIso8601String();
        }

        try {
            $response = $this->client()->post($this->messagesEndpoint($url), [
                'http_errors' => false,
                'timeout' => (float) config('services.whatsapp_gateway.timeout', 15),
                'connect_timeout' => (float) config('services.whatsapp_gateway.connect_timeout', 5),
                'headers' => [
                    'Authorization' => 'Bearer '.preg_replace('/^Bearer\s+/i', '', trim($token)),
                    'Accept' => 'application/json',
                    'Idempotency-Key' => 'sam-'.($reference ?? (string) str()->uuid()),
                ],
                'json' => $payload,
            ]);

            $statusCode = $response->getStatusCode();

            if ($statusCode < 200 || $statusCode >= 300) {
                Log::error('Gagal mengirim pesan WhatsApp via WAG.', [
                    'receiver' => $target,
                    'purpose' => $purpose,
                    'status' => $statusCode,
                    'body' => mb_substr((string) $response->getBody(), 0, 1000),
                ]);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::error('Gagal mengirim pesan WhatsApp via WAG: '.$e->getMessage(), [
                'receiver' => $target,
                'purpose' => $purpose,
            ]);

            return false;
        }
    }

    public function normalizeTarget($phoneNumber): ?string
    {
        if ($phoneNumber === null) {
            return null;
        }

        $phoneNumber = trim((string) $phoneNumber);

        if ($phoneNumber === '') {
            return null;
        }

        $target = preg_replace('/\D+/', '', $phoneNumber);
        $countryCode = preg_replace('/\D+/', '', (string) config('services.whatsapp_gateway.country_code', '62'));

        if ($target === null || $target === '') {
            return null;
        }

        if (str_starts_with($target, '00')) {
            $target = substr($target, 2);
        }

        if ($countryCode !== null && $countryCode !== '') {
            if (str_starts_with($target, '0')) {
                $target = $countryCode.ltrim($target, '0');
            } elseif (str_starts_with($target, '8')) {
                $target = $countryCode.$target;
            } elseif (str_starts_with($target, $countryCode.'0')) {
                $target = $countryCode.substr($target, strlen($countryCode) + 1);
            }
        }

        $digitCount = strlen($target);
        $minDigits = (int) config('services.whatsapp_gateway.min_digits', 10);
        $maxDigits = (int) config('services.whatsapp_gateway.max_digits', 15);

        if ($digitCount < $minDigits || $digitCount > $maxDigits) {
            return null;
        }

        return $target;
    }

    /**
     * WAG_URL is the WagHub base URL. A value that already ends in the messages path is used as it is.
     */
    private function messagesEndpoint(string $baseUrl): string
    {
        $baseUrl = rtrim(trim($baseUrl), '/');

        if (str_ends_with($baseUrl, self::MESSAGES_PATH)) {
            return $baseUrl;
        }

        return $baseUrl.self::MESSAGES_PATH;
    }

    private function client(): Client
    {
        return $this->client ?? new Client;
    }
}
