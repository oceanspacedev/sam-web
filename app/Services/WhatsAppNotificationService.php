<?php

namespace App\Services;

use Carbon\CarbonInterface;
use RuntimeException;

class WhatsAppNotificationService
{
    public function __construct(
        private readonly WhatsAppGateway $gateway,
        private readonly WhatsAppMessageBuilder $messages,
    ) {}

    public function sendOtp(string $target, string $otp, CarbonInterface $expiresAt): void
    {
        if (app()->environment('testing')) {
            return;
        }

        if (! $this->gateway->send($target, $this->messages->otpMessage($otp), WhatsAppGateway::PURPOSE_OTP, $expiresAt)) {
            throw new RuntimeException('Gagal mengirim OTP WhatsApp.');
        }
    }

    public function sendAccountRegistered(string $target, ?string $name = null): void
    {
        if (app()->environment('testing')) {
            return;
        }

        if (! $this->gateway->send($target, $this->messages->accountRegisteredMessage($name))) {
            throw new RuntimeException('Gagal mengirim notifikasi WhatsApp akun terdaftar.');
        }
    }

    public function sendOutletRequest(string $target, string $title, string $body, string $reference): void
    {
        if (! $this->gateway->send($target, $this->messages->outletRequestMessage($title, $body), reference: $reference)) {
            throw new RuntimeException('Gagal mengirim notifikasi WhatsApp pengajuan outlet.');
        }
    }
}
