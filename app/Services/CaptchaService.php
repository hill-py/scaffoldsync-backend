<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class CaptchaService
{
    public function generate(): array
    {
        $siteKey = config('services.recaptcha.site_key');
        $secretKey = config('services.recaptcha.secret_key');

        // Jika Google reCAPTCHA aktif, kirim site_key ke frontend Web
        if (! empty($siteKey) && ! empty($secretKey)) {
            return [
                'provider' => 'google_recaptcha',
                'site_key' => $siteKey,
            ];
        }

        // Fallback CAPTCHA berbasis token (untuk Mobile Flutter atau jika key belum diisi)
        $a = random_int(1, 9);
        $b = random_int(1, 9);
        $c = random_int(1, 9);
        $answer = (string) ($a + $b + $c);
        $token = Str::uuid()->toString();

        Cache::put("captcha:{$token}", $answer, now()->addMinutes(5));

        $text = "{$a} + {$b} + {$c} = ?";
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="140" height="44" viewBox="0 0 140 44">'
            . '<rect width="140" height="44" rx="8" fill="#F1F5F9"/>'
            . '<line x1="10" y1="12" x2="130" y2="34" stroke="#CBD5E1" stroke-width="1.5"/>'
            . '<line x1="15" y1="36" x2="125" y2="10" stroke="#94A3B8" stroke-width="1"/>'
            . '<text x="70" y="28" font-family="monospace" font-size="18" font-weight="bold" fill="#0F172A" text-anchor="middle">'
            . $text
            . '</text></svg>';

        return [
            'provider' => 'token_math',
            'captcha_token' => $token,
            'captcha_svg' => 'data:image/svg+xml;base64,' . base64_encode($svg),
            'captcha_question' => $text,
        ];
    }

    public function verify(?string $token, ?string $answer = null, ?string $ip = null): bool
    {
        $secretKey = config('services.recaptcha.secret_key');

        // 1. Verifikasi Google reCAPTCHA jika token berasal dari widget Google (biasanya panjang > 40 karakter)
        if (! empty($secretKey) && ! empty($token) && strlen($token) > 40) {
            $response = Http::asForm()->post('https://www.google.com/recaptcha/api/siteverify', [
                'secret' => $secretKey,
                'response' => $token,
                'remoteip' => $ip,
            ]);

            return (bool) ($response->json('success') ?? false);
        }

        // 2. Verifikasi Token CAPTCHA Lokal (untuk Mobile Flutter)
        if (! $token || $answer === null || trim($answer) === '') {
            return false;
        }

        $expected = Cache::pull("captcha:{$token}");
        return $expected !== null && trim($answer) === $expected;
    }
}
