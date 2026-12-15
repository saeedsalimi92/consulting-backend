<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ZarinpalBookingFlowTest extends TestCase
{
    use RefreshDatabase;

    private const AUTHORITY='S00000000000000000000000000000000000';
    private const CALLBACK='/api/booking/payments/callback';

    private function checkout(array $verifyResponse=['data'=>['code'=>100,'ref_id'=>1742]]): array
    {
        config([
            'booking.payment_driver'=>'zarinpal', 'booking.zarinpal.sandbox'=>true,
            'booking.zarinpal.sandbox_merchant_id'=>'00000000-0000-4000-8000-000000000001',
            'booking.zarinpal.return_url'=>'https://frontend.example.test',
        ]);
        DB::table('booking_gateway_settings')->update(['enabled'=>false]);
        Http::preventStrayRequests();
        Http::fake([
            'https://sandbox.zarinpal.com/pg/v4/payment/request.json'=>Http::response(['data'=>['code'=>100,'authority'=>self::AUTHORITY]]),
            'https://sandbox.zarinpal.com/pg/v4/payment/verify.json'=>Http::response($verifyResponse),
        ]);
        $client=User::create(['name'=>'Booking client','first_name'=>'Booking','last_name'=>'Client','phone'=>'+989121111111','phone_verified_at'=>now(),'email'=>'booking-client@example.test','password'=>'password-123456']);
        $counselorUser=User::create(['name'=>'Counselor user','email'=>'counselor@example.test','password'=>'password-123456']);
        $counselor=DB::table('counselors')->insertGetId(['name'=>'Counselor A','slug'=>'counselor-a','user_id'=>$counselorUser->id,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        $service=DB::table('booking_services')->insertGetId(['title'=>'Session 60','duration_minutes'=>60,'price_irr'=>800000,'deposit_irr'=>0,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('counselor_booking_services')->insert(['counselor_id'=>$counselor,'booking_service_id'=>$service,'price_irr'=>1200000,'commission_type'=>'percentage','commission_value'=>25]);
        $date=now('Asia/Tehran')->addDays(5)->startOfDay();
        DB::table('counselor_working_hours')->insert(['counselor_id'=>$counselor,'weekday'=>$date->dayOfWeek,'starts_at'=>'09:00:00','ends_at'=>'11:00:00','is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        $token=$client->createToken('client',['client'])->plainTextToken;
        $booking=$this->withSanctumToken($token)->postJson('/api/booking/reservations',[
            'counselor_id'=>$counselor,'service_id'=>$service,'starts_at'=>$date->copy()->addHours(9)->toIso8601String(),
            'mode'=>'online','payment_option'=>'full',
        ])->assertCreated()->json('data.id');
        $route="/api/booking/my-reservations/$booking/payments";
        $payload=['amount_irr'=>1200000,'idempotency_key'=>'zarinpal-attempt'];
        $payment=$this->withSanctumToken($token)->postJson($route,$payload)->assertCreated()
            ->assertJsonPath('data.provider','zarinpal')->assertJsonPath('data.status','pending')->json('data');
        $this->withSanctumToken($token)->postJson($route,$payload)->assertOk()
            ->assertJsonPath('data.payment_id',$payment['payment_id'])->assertJsonPath('data.url',$payment['url']);
        Http::assertSentCount(1);

        return [$booking,$payment];
    }

    public function test_duplicate_callback_creates_exactly_one_payment_receipt(): void
    {
        [$booking,$payment]=$this->checkout();
        $url=self::CALLBACK.'?Authority='.self::AUTHORITY.'&Status=OK&amount=1';
        for($i=0;$i<2;$i++){
            $this->get($url)->assertStatus(303)->assertRedirect("https://frontend.example.test/account/appointments/$booking?payment=verified");
        }
        Http::assertSentCount(2);
        Http::assertSent(fn($request)=>str_ends_with($request->url(),'/verify.json') && $request['amount']===1200000);
        $this->assertSame(1,DB::table('booking_receipts')->where('payment_id',$payment['payment_id'])->count());
        $this->assertSame('confirmed',DB::table('bookings')->where('id',$booking)->value('status'));
        $this->assertSame(1200000,(int)DB::table('bookings')->where('id',$booking)->value('paid_irr'));
    }

    public function test_cancelled_and_expired_returns_do_not_call_verify(): void
    {
        [$booking,$payment]=$this->checkout();
        $this->get(self::CALLBACK.'?Authority='.self::AUTHORITY.'&Status=NOK')->assertStatus(303)
            ->assertRedirect("https://frontend.example.test/account/appointments/$booking?payment=cancelled");
        DB::table('bookings')->where('id',$booking)->update(['hold_expires_at'=>now()->utc()->subMinute()]);
        $this->getJson(self::CALLBACK.'?Authority='.self::AUTHORITY.'&Status=OK')->assertStatus(409);
        Http::assertSentCount(1);
        $this->assertSame('pending',DB::table('booking_payments')->where('id',$payment['payment_id'])->value('status'));
        $this->assertSame(0,DB::table('booking_receipts')->count());
    }
    public function test_provider_rejection_does_not_confirm_booking(): void
    {
        [$booking,$payment]=$this->checkout(['errors'=>['code'=>-50,'message'=>'Amount mismatch']]);
        $this->get(self::CALLBACK.'?Authority='.self::AUTHORITY.'&Status=OK&amount=1')->assertStatus(303)
            ->assertRedirect("https://frontend.example.test/account/appointments/$booking?payment=unverified");
        Http::assertSent(fn($request)=>str_ends_with($request->url(),'/verify.json') && $request['amount']===1200000);
        $this->assertSame('pending',DB::table('booking_payments')->where('id',$payment['payment_id'])->value('status'));
        $this->assertSame('held',DB::table('bookings')->where('id',$booking)->value('status'));
        $this->assertSame(0,DB::table('booking_receipts')->count());
    }
}
