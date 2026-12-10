<?php

namespace App\Services\Security;

use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorService
{
    public function __construct(private readonly Google2FA $google2fa) {}

    public function generateSecret(): string
    {
        return $this->google2fa->generateSecretKey();
    }

    public function getQrCodeDataUri(string $email, string $secret): string
    {
        $otpAuthUrl = $this->google2fa->getQRCodeUrl(
            config('app.name', 'AFRIK'),
            $email,
            $secret
        );

        $renderer = new ImageRenderer(new RendererStyle(220), new SvgImageBackEnd());
        $svg = (new Writer($renderer))->writeString($otpAuthUrl);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    public function verifyCode(string $secret, string $code): bool
    {
        $code = trim($code);
        if (! preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        return (bool) $this->google2fa->verifyKey($secret, $code, 1);
    }

    /**
     * Return the matching TOTP counter, not a Unix timestamp.
     * The counter is persisted to prevent the same code being reused.
     */
    public function verifyCodeAndGetTimeStep(string $secret, string $code): ?int
    {
        $code = trim($code);
        if (! preg_match('/^\d{6}$/', $code)) {
            return null;
        }

        $currentStep = $this->google2fa->getTimestamp();
        foreach ([$currentStep - 1, $currentStep, $currentStep + 1] as $step) {
            if ($step < 0) {
                continue;
            }

            if ($this->google2fa->verifyKey($secret, $code, 0, $step)) {
                return $step;
            }
        }

        return null;
    }

    public function generateRecoveryCodes(int $count = 10): array
    {
        $plainCodes = [];
        $hashedCodes = [];

        for ($index = 0; $index < $count; $index++) {
            $code = strtoupper(Str::random(4).'-'.Str::random(4).'-'.Str::random(4));
            $plainCodes[] = $code;
            $hashedCodes[] = Hash::make($code);
        }

        return ['plain' => $plainCodes, 'hashed' => $hashedCodes];
    }

    public function consumeRecoveryCode(array $hashedCodes, string $submittedCode): array|false
    {
        $submittedCode = strtoupper(trim($submittedCode));

        foreach ($hashedCodes as $index => $hashedCode) {
            if (Hash::check($submittedCode, $hashedCode)) {
                unset($hashedCodes[$index]);
                return ['valid' => true, 'remaining' => array_values($hashedCodes)];
            }
        }

        return false;
    }
}
