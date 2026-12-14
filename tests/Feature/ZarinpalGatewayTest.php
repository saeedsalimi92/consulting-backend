<?php

namespace Tests\Feature;

use App\Services\Payments\ZarinpalGateway;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ZarinpalGatewayTest extends TestCase
{
    private const SANDBOX = 'https://sandbox.zarinpal.com';
    private const AUTHORITY = 'S00000000000000000000000000000000000';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'booking.zarinpal.sandbox' => true,
            'booking.zarinpal.sandbox_merchant_id' => '00000000-0000-4000-8000-000000000001',
            'booking.zarinpal.live_enabled' => false,
        ]);
        Http::preventStrayRequests();
    }

    public function test_checkout_uses_rials_and_does_not_send_client_data(): void
    {
        Http::fake([self::SANDBOX.'/*' => Http::response(['data' => ['code' => 100, 'authority' => self::AUTHORITY]])]);
        $result = (new ZarinpalGateway)->initiate(251000, 'https://merchant.example/callback');

        $this->assertSame(self::SANDBOX.'/pg/StartPay/'.self::AUTHORITY, $result['url']);
        Http::assertSent(fn(Request $request) => $request->url() === self::SANDBOX.'/pg/v4/payment/request.json'
            && $request->data() === [
                'merchant_id' => config('booking.zarinpal.sandbox_merchant_id'),
                'amount' => 251000,
                'currency' => 'IRR',
                'callback_url' => 'https://merchant.example/callback',
                'description' => 'Online payment',
                'metadata' => ['auto_verify' => false],
            ]);
    }

    public function test_verification_recovers_a_previously_verified_payment(): void
    {
        Http::fake([self::SANDBOX.'/*' => Http::sequence()
            ->push(['data' => ['code' => 100, 'ref_id' => 1742]])
            ->push(['data' => ['code' => 101, 'ref_id' => 1742]])]);
        $gateway = new ZarinpalGateway;
        $this->assertSame('1742', $gateway->verify(self::AUTHORITY, 251000));
        $this->assertSame('1742', $gateway->verify(self::AUTHORITY, 251000));
        Http::assertSent(fn(Request $request) => $request->url() === self::SANDBOX.'/pg/v4/payment/verify.json'
            && $request['amount'] === 251000 && $request['authority'] === self::AUTHORITY);
        Http::assertSentCount(2);
    }

    public function test_live_mode_is_disabled_by_default(): void
    {
        config(['booking.zarinpal.sandbox' => false]);
        Http::fake();
        try {
            (new ZarinpalGateway)->initiate(251000, 'https://merchant.example/callback');
            $this->fail('Live payments must be disabled until explicitly enabled.');
        } catch (HttpException $error) {
            $this->assertSame(503, $error->getStatusCode());
        }
        Http::assertNothingSent();
    }
}
