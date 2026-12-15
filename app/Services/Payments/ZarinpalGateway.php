<?php

namespace App\Services\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class ZarinpalGateway implements PaymentGateway
{
    private const LIVE = 'https://payment.zarinpal.com';
    private const SANDBOX = 'https://sandbox.zarinpal.com';

    public function initiate(int $amountIrr, string $callbackUrl): array
    {
        $sandbox = (bool) config('booking.zarinpal.sandbox', true);
        $data = $this->request('request', $sandbox, [
            'amount' => $amountIrr,
            'currency' => 'IRR',
            'callback_url' => $callbackUrl,
            'description' => 'Online payment',
            'metadata' => ['auto_verify' => false],
        ]);
        $authority = $data['authority'] ?? null;
        abort_unless((int) ($data['code'] ?? 0) === 100 && is_string($authority)
            && self::validAuthority($authority)
            && str_starts_with($authority, $sandbox ? 'S' : 'A'), 502, 'Payment gateway did not create a checkout');

        return ['authority' => $authority, 'url' => $this->checkoutUrl($authority)];
    }

    public function checkoutUrl(string $authority): string
    {
        abort_unless(self::validAuthority($authority), 422, 'Invalid payment authority');
        return (str_starts_with($authority, 'S') ? self::SANDBOX : self::LIVE)
            . '/pg/StartPay/' . rawurlencode($authority);
    }

    public function verify(string $authority, int $amountIrr): ?string
    {
        if (!self::validAuthority($authority)) {
            return null;
        }

        $data = $this->request('verify', str_starts_with($authority, 'S'), [
            'authority' => $authority,
            'amount' => $amountIrr,
        ]);
        $reference = $data['ref_id'] ?? null;
        if (!in_array((int) ($data['code'] ?? 0), [100, 101], true)
            || !(is_int($reference) || is_string($reference))
            || !ctype_digit((string) $reference) || (int) $reference < 1) {
            return null;
        }

        return (string) $reference;
    }

    public static function validAuthority(string $authority): bool
    {
        return preg_match('/\\A[AS][A-Za-z0-9]{35}\\z/', $authority) === 1;
    }

    private function request(string $action, bool $sandbox, array $fields): array
    {
        if (!$sandbox) {
            abort_unless(config('booking.zarinpal.live_enabled') === true, 503, 'Live payments are disabled');
        } else {
            // A sandbox payment must never confirm a real appointment.
            abort_if(app()->environment('production'), 503, 'Sandbox is disabled in production');
        }
        $merchant = config($sandbox ? 'booking.zarinpal.sandbox_merchant_id' : 'booking.zarinpal.merchant_id');
        abort_unless(is_string($merchant) && preg_match('/\\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\\z/i', $merchant) === 1,
            503, 'Payment gateway is not configured');
        try {
            $response = Http::acceptJson()->asJson()->withOptions(['allow_redirects' => false])
                ->connectTimeout(3)->timeout(8)->post(($sandbox ? self::SANDBOX : self::LIVE)
                    ."/pg/v4/payment/{$action}.json", ['merchant_id' => $merchant] + $fields);
        } catch (ConnectionException) {
            abort(502, 'Payment gateway is unavailable');
        }
        abort_if($response->serverError() || $response->redirect(), 502, 'Payment gateway is unavailable');
        $data = $response->json('data');
        return is_array($data) ? $data : [];
    }
}
