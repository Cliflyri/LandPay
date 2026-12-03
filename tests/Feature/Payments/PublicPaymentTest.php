<?php
namespace Tests\Feature\Payments;
use App\Mail\PublicPaymentMail;
use App\Models\{AdminNotice, AppSetting, PublicPayment, PublicPaymentEmail, User};
use App\Services\PublicPaymentEmailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Crypt, Http, Mail};
use Tests\TestCase;
class PublicPaymentTest extends TestCase
{
    use RefreshDatabase;
    private string $origin = 'https://mohavedeals.com';

    private function configure(): void
    {
        config(['app.url'=>'https://landpay.mohavedeals.com']);
        AppSetting::putMany([
            'public_payments_enabled'=>'1','public_payment_methods'=>'card,zelle','public_payment_admin_email'=>'1',
            'admin_notice_email_address'=>'admin@example.com','payment_card_enabled'=>'1','card_provider'=>'square',
            'square_checkout_experience'=>'landpay','square_environment'=>'sandbox','square_application_id'=>'APP',
            'square_public_id'=>'LOCATION','square_processing_fee_enabled'=>'1','square_processing_fee_percent'=>'2.9',
            'square_processing_fee_amount'=>'30','payment_zelle_recipient'=>'pay@example.com',
        ]);
        AppSetting::putEncrypted('square_api_secret','secret');
        AppSetting::putEncrypted('square_webhook_secret','webhook-secret');
        Http::preventStrayRequests();
        Mail::fake();
    }
    private function postPublic(string $path, array $data)
    {
        return $this->withHeader('Origin',$this->origin)->postJson($this->origin.'/pay/'.$path,$data);
    }
    private function checkout(string $type = 'CREDIT'): array
    {
        $token = $this->get($this->origin.'/pay/')->assertOk()->viewData('token');
        $quote = $this->postPublic('quote',[
            'token'=>$token,'amount'=>'100.00','payer_name'=>'Jane Doe','payer_email'=>'jane@example.com',
            'purpose'=>'Auction deposit','card_type'=>$type,
        ])->assertOk()->json();
        return ['token'=>$token,'quote'=>$quote['quote'],'source_id'=>'test-source'];
    }
    private function fakeSquare(string $actualType = 'CREDIT'): void
    {
        $authorized = [];
        Http::fake(function ($request) use (&$authorized,$actualType) {
            if ((str_ends_with($request->url(),'/complete') || str_ends_with($request->url(),'/cancel')) && $request->body() !== '{}') {
                return Http::response(['errors'=>[['code'=>'BAD_REQUEST','detail'=>'Expected a JSON object.']]],400);
            }
            if (str_ends_with($request->url(),'/complete')) return Http::response(['payment'=>array_replace($authorized,['status'=>'COMPLETED'])]);
            if (str_ends_with($request->url(),'/cancel')) return Http::response(['payment'=>array_replace($authorized,['status'=>'CANCELED'])]);
            $authorized = [
                'id'=>'square-public-1','reference_id'=>$request['reference_id'],'amount_money'=>$request['amount_money'],
                'location_id'=>$request['location_id'],'status'=>'APPROVED','card_details'=>['card'=>['card_type'=>$actualType]],
            ];
            $this->assertFalse($request['autocomplete']);
            return Http::response(['payment'=>$authorized]);
        });
    }
    private function webhook(PublicPayment $payment, array $changes = [])
    {
        $provider = array_replace([
            'id'=>'square-public-1','reference_id'=>$payment->uuid,'status'=>'COMPLETED','location_id'=>'LOCATION',
            'amount_money'=>['amount'=>$payment->amount,'currency'=>'USD'],
        ],$changes);
        $payload = json_encode(['type'=>'payment.updated','data'=>['object'=>['payment'=>$provider]]]);
        $url = 'https://landpay.mohavedeals.com/webhooks/square';
        $signature = base64_encode(hash_hmac('sha256',$url.$payload,'webhook-secret',true));
        return $this->call('POST',$url,[],[],[],['CONTENT_TYPE'=>'application/json','HTTP_X_SQUARE_HMACSHA256_SIGNATURE'=>$signature],$payload);
    }

    public function test_page_is_disabled_by_default_and_bound_to_main_domain_without_sessions(): void
    {
        $this->get($this->origin.'/pay/')->assertOk()->assertSee('Payments are currently unavailable')
            ->assertHeader('X-Robots-Tag','noindex, nofollow, noarchive')->assertHeaderMissing('Set-Cookie');
        $this->get('https://landpay.mohavedeals.com/pay/')->assertNotFound();
        $this->configure();
        $page = $this->get($this->origin.'/pay/')->assertOk()->assertSee('Step 1')->assertSee('Step 2')->assertSee('pay@example.com')->assertDontSee('Notify Admin');
        $this->assertStringNotContainsString('landpay.mohavedeals.com',$page->getContent());
        $this->assertStringContainsString('frame-ancestors https://mohavedeals.com',$page->headers->get('Content-Security-Policy'));
        $this->withHeader('Origin','https://other.example')->postJson($this->origin.'/pay/status',['token'=>'x'])->assertForbidden();
    }

    public function test_card_payment_is_independent_idempotent_and_emails_do_not_recharge(): void
    {
        $this->configure(); $this->fakeSquare(); $data = $this->checkout();
        $this->postPublic('charge',$data)->assertOk()->assertJson(['status'=>'received','base'=>10000,'fee'=>320,'total'=>10320]);
        $this->postPublic('charge',$data)->assertOk()->assertJson(['status'=>'received']);
        $payment = PublicPayment::sole();
        $this->webhook($payment)->assertOk();
        $this->webhook($payment)->assertOk();
        Http::assertSentCount(2);
        $this->assertDatabaseCount('public_payments',1);
        $this->assertDatabaseCount('payments',0);
        $this->assertDatabaseCount('payment_plans',0);
        $this->assertDatabaseCount('clients',0);
        $this->assertSame(1,AdminNotice::where('type','public_payment_received')->count());
        $notice = AdminNotice::where('type','public_payment_received')->sole();
        $this->assertNull($notice->client_id);
        $this->assertNull($notice->payment_plan_id);
        $this->assertDatabaseCount('public_payment_emails',2);
        $this->artisan('public-payments:process')->assertSuccessful();
        $this->artisan('public-payments:process')->assertSuccessful();
        Mail::assertSent(PublicPaymentMail::class,2);
        Http::assertSentCount(2);
        $payerMail = new PublicPaymentMail($payment,'payer');
        $this->assertStringNotContainsString('landpay.mohavedeals.com',$payerMail->render());
    }

    public function test_timeout_recovers_from_webhook_even_when_public_page_is_disabled(): void
    {
        $this->configure(); $data = $this->checkout();
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('timeout'));
        $this->postPublic('charge',$data)->assertOk()->assertJson(['status'=>'review_required']);
        $payment = PublicPayment::sole();
        $this->postPublic('charge',$data)->assertOk()->assertJson(['status'=>'review_required']);
        $this->assertDatabaseCount('public_payments',1);
        AppSetting::putMany(['public_payments_enabled'=>'0']);
        $this->webhook($payment)->assertOk();
        $this->postPublic('status',['token'=>$data['token']])->assertOk()->assertJson(['status'=>'received']);
        $this->assertDatabaseCount('public_payment_emails',2);
    }

    public function test_forged_fee_card_type_is_cancelled_before_capture(): void
    {
        $this->configure(); $this->fakeSquare('CREDIT');
        $this->postPublic('charge',$this->checkout('DEBIT'))->assertOk()->assertJson(['status'=>'failed']);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(),'/complete'));
        Http::assertSent(fn ($request) => str_ends_with($request->url(),'/cancel'));
        $this->assertDatabaseCount('public_payment_emails',0);
    }

    public function test_limits_disabled_methods_and_changed_settings_are_enforced_on_server(): void
    {
        $this->configure(); $data = $this->checkout();
        AppSetting::putMany(['public_payment_maximum'=>'5000']);
        $this->postPublic('charge',$data)->assertUnprocessable();
        AppSetting::putMany(['public_payment_maximum'=>'','public_payment_methods'=>'zelle']);
        $this->postPublic('charge',$data)->assertUnprocessable();
        Http::assertNothingSent();
        $this->postPublic('status',['token'=>'tampered'])->assertUnprocessable();
    }

    public function test_mismatched_webhook_cannot_mark_payment_received(): void
    {
        $this->configure(); $data = $this->checkout();
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('timeout'));
        $this->postPublic('charge',$data)->assertOk();
        $payment = PublicPayment::sole();
        $this->webhook($payment,['amount_money'=>['amount'=>1,'currency'=>'USD']])->assertOk();
        $this->assertSame('review_required',$payment->fresh()->status);
        $this->assertDatabaseCount('public_payment_emails',0);
    }

    public function test_admin_email_toggle_does_not_disable_payer_email_or_notice_and_failed_email_can_retry(): void
    {
        $this->configure(); AppSetting::putMany(['public_payment_admin_email'=>'0']);
        $this->fakeSquare(); $this->postPublic('charge',$this->checkout())->assertOk();
        $email = PublicPaymentEmail::sole();
        $this->assertSame('payer',$email->audience);
        Mail::swap(new \Illuminate\Mail\MailManager($this->app));
        Mail::shouldReceive('to')->once()->andReturnSelf();
        Mail::shouldReceive('send')->once()->andThrow(new \RuntimeException('mail offline'));
        app(PublicPaymentEmailService::class)->deliver($email);
        $this->assertSame('failed',$email->fresh()->status);
        $this->assertSame('received',PublicPayment::sole()->status);
        Mail::swap(new \Illuminate\Mail\MailManager($this->app)); Mail::fake();
        app(PublicPaymentEmailService::class)->deliver($email->fresh());
        app(PublicPaymentEmailService::class)->deliver($email->fresh());
        Mail::assertSent(PublicPaymentMail::class,1);
        Http::assertSentCount(2);
        $this->assertSame(1,AdminNotice::where('type','public_payment_received')->count());
    }

    public function test_settings_and_payment_details_require_admin_and_validate_limits(): void
    {
        $this->configure();
        $this->get('/admin/public-payments')->assertRedirect('/admin/login');
        $admin = User::factory()->create();
        $this->actingAs($admin)->get(route('admin.payment-methods.index'))->assertOk()->assertSee('Public payments');
        $this->put(route('admin.public-payments.settings'),['enabled'=>'1','methods'=>['card','zelle'],'minimum'=>'20.00','maximum'=>'10.00','confirmation'=>'Thanks'])->assertSessionHasErrors('maximum');
        $this->put(route('admin.public-payments.settings'),['enabled'=>'1','admin_email'=>'0','methods'=>['card'],'minimum'=>'10.00','maximum'=>'','confirmation'=>'Thank you!'])->assertSessionHasNoErrors();
        $this->assertSame('1000',AppSetting::valueFor('public_payment_minimum'));
        $this->assertSame('card',AppSetting::valueFor('public_payment_methods'));
    }
    public function test_unresolved_payment_does_not_block_a_new_attempt_with_the_same_email(): void
    {
        $this->configure();
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('timeout'));
        $old = $this->checkout();
        $this->postPublic('charge',$old)->assertOk()->assertJson(['status'=>'review_required']);
        Http::swap(new \Illuminate\Http\Client\Factory());
        $this->fakeSquare();
        $new = $this->checkout();
        $this->postPublic('charge',$new)->assertOk()->assertJson(['status'=>'received']);
        $this->postPublic('charge',$new)->assertOk()->assertJson(['status'=>'received']);
        $this->postPublic('charge',$old)->assertOk()->assertJson(['status'=>'review_required']);
        Http::assertSentCount(2);
        $this->assertDatabaseCount('public_payments',2);
        $this->assertSame(2,PublicPayment::where('payer_email','jane@example.com')->count());
    }

    public function test_admin_status_check_reports_authorization_failure_and_completion_without_charging(): void
    {
        $this->configure();
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('timeout'));
        $checkout = $this->checkout();
        $this->postPublic('charge',$checkout)->assertOk();
        $payment = PublicPayment::sole();
        $payment->update(['provider_payment_id'=>'square-public-1']);
        $provider = ['id'=>'square-public-1','reference_id'=>$payment->uuid,'location_id'=>'LOCATION',
            'amount_money'=>['amount'=>$payment->amount,'currency'=>'USD'],'status'=>'APPROVED'];
        $admin = User::factory()->create();
        $this->actingAs($admin);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => Http::response(['payment'=>$provider]));
        $this->post(route('admin.public-payments.check',$payment))
            ->assertSessionHas('warning',fn ($text) => str_contains($text,'has not been captured'));
        $this->assertSame('review_required',$payment->fresh()->status);
        $this->postPublic('status',['token'=>$checkout['token']])->assertOk()->assertJson([
            'message'=>'Square authorized this payment, but it has not been captured. A pending hold may appear on your card, but will eventually expire. Please check your card before trying again.',
        ]);
        Http::assertSent(fn ($request) => $request->method() === 'GET');
        Http::assertSentCount(1);

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => Http::response([],503));
        $this->post(route('admin.public-payments.check',$payment))
            ->assertSessionHas('warning',fn ($text) => str_contains($text,'Could not retrieve'));
        $this->assertSame('review_required',$payment->fresh()->status);

        $provider['status'] = 'COMPLETED';
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => Http::response(['payment'=>$provider]));
        $this->post(route('admin.public-payments.check',$payment))
            ->assertSessionHas('success',fn ($text) => str_contains($text,'completed'));
        $this->assertSame('received',$payment->fresh()->status);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

}
