<?php

namespace App\Services\Security;

use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Writer;
use PragmaRX\Google2FA\Google2FA;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class TwoFactorService
{
    private Google2FA $google2fa;

    public function __construct()
    {
        $this->google2fa = new Google2FA();
    }

    public function generateSecret(): string
    {
        return $this->google2fa->generateSecretKey();
    }

    public function getQrCodeDataUri(string $email, string $secret): string
    {
        $url = $this->google2fa->getQRCodeUrl(
            config('app.name', 'AFRIK'),
            $email,
            $secret
        );

        $renderer = new ImageRenderer(
            new RendererStyle(220),
            new SvgImageBackEnd()
        );

        $writer = new Writer($renderer);
        $svg = $writer->writeString($url);

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /**
     * Verify a Google Authenticator code.
     *
     * Preserves the existing login verification behavior.
     */
    public function verifyCode(string $secret, string $code): bool
    {
        $code = trim($code);

        if (! preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        return $this->google2fa->verifyKey($secret, $code, 1);
    }

    /**
     * Verify a TOTP code and return its matching 30-second time step.
     *
     * Returns null if the code is invalid.
     * Used by payout authorization to enforce replay protection.
     */


// public function verifyCodeAndGetTimeStep(
//     string $secret,
//     string $code
// ): ?int {
//     $code = trim($code);

//     if (! preg_match('/^\d{6}$/', $code)) {
//         return null;
//     }

//     $currentStep = intdiv(time(), 30);

//     foreach ([
//         $currentStep - 1,
//         $currentStep,
//         $currentStep + 1,
//     ] as $step) {
//         if ($step < 0) {
//             continue;
//         }

//         $valid = $this->google2fa->verifyKey(
//             $secret,
//             $code,
//             0,
//             $step * 30
//         );

//         if ($valid) {
//             return $step;
//         }
//     }

//     return null;
// }

   
    public function verifyCodeAndGetTimeStep(
        string $secret,
        string $code
    ): ?int {
        $code = trim($code);

        if (! preg_match('/^\d{6}$/', $code)) {
            return null;
        }

        $currentStep = intdiv(time(), 30);

        foreach ([
            $currentStep - 1,
            $currentStep,
            $currentStep + 1,
        ] as $step) {
            if ($step < 0) {
                continue;
            }

            $valid = $this->google2fa->verifyKey(
                $secret,
                $code,
                0,
                $step
            );

            if ($valid) {
                return $step;
            }
        }

        return null;
    }

    public function generateRecoveryCodes(int $count = 10): array
    {
        $plainCodes = [];
        $hashedCodes = [];

        for ($i = 0; $i < $count; $i++) {
            $code = strtoupper(
                Str::random(4) . '-' . Str::random(4) . '-' . Str::random(4)
            );

            $plainCodes[] = $code;
            $hashedCodes[] = Hash::make($code);
        }

        return [
            'plain' => $plainCodes,
            'hashed' => $hashedCodes,
        ];
    }

    public function consumeRecoveryCode(
        array $hashedCodes,
        string $submittedCode
    ): array|false {
        $submittedCode = strtoupper(trim($submittedCode));

        foreach ($hashedCodes as $index => $hashedCode) {
            if (Hash::check($submittedCode, $hashedCode)) {
                unset($hashedCodes[$index]);

                return [
                    'valid' => true,
                    'remaining' => array_values($hashedCodes),
                ];
            }
        }

        return false;
    }
}
