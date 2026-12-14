<?php

namespace Tests\Feature;

use App\Services\Sms\SmsIrProvider;
use App\Services\Sms\SmsIrTemplateParameters;
use DateTimeImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SmsIrApprovedTemplateTest extends TestCase
{
    public function test_exact_case_and_minimized_payloads_at_transport_boundary(): void
    {
        config([
            'services.sms_ir.mode' => 'production',
            'services.sms_ir.production_api_key' => 'fake-test-only',
            'services.sms_ir.live_send_enabled' => true,
            'services.sms_ir.base_url' => 'https://api.sms.ir/v1',
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://api.sms.ir/v1/send/verify' => Http::response(['status' => 1, 'data' => ['messageId' => 1]])]);

        $provider = new SmsIrProvider;
        $provider->sendTemplate('9123456789', '563305', SmsIrTemplateParameters::otp('563305', '123456'), 'login-test');
        $provider->sendTemplate('9123456789', '593073', SmsIrTemplateParameters::bookingDate(
            '593073', 'confirmed', new DateTimeImmutable('2026-12-14T22:00:00Z')
        ), 'booking-test');

        Http::assertSent(fn(Request $request) => $request['templateId'] === 563305
            && $request['parameters'] === [['name' => 'CODE', 'value' => '123456']]);
        Http::assertSent(fn(Request $request) => $request['templateId'] === 593073
            && $request['parameters'] === [['name' => 'DATE', 'value' => '2026/12/15 01:30']]);
        Http::assertSentCount(2);
    }

    public function test_other_template_and_event_mappings_are_unchanged(): void
    {
        $startsAt = new DateTimeImmutable('2026-12-14T22:00:00Z');
        $this->assertSame(['Code' => '123456'], SmsIrTemplateParameters::otp('123456', '123456'));
        $this->assertNull(SmsIrTemplateParameters::bookingDate('222222', 'confirmed', $startsAt));
        $this->assertNull(SmsIrTemplateParameters::bookingDate('593073', 'cancelled', $startsAt));
    }
}
