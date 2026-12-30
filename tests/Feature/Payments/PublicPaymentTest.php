<?php
namespace Tests\Feature\Payments;
use App\Mail\PublicPaymentMail;
use App\Models\{AdminNotice, AppSetting, PublicPayment, PublicPaymentEmail, User};
use App\Services\PublicPaymentEmailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Crypt, Http, Mail, Log};
use Tests\TestCase;
class PublicPaymentTest extends TestCase
{
    use RefreshDatabase;
    private string $origin = 'https://mohavedeals.com';

    private function configure(): void
    {
        config(['app.url'=>'https://landpay.mohavedeals.com', 'public_payments.reservation_details_url'=>'https://mohavedeals.com/site/reservationDetails']);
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
    private function fakeSquare(string $actualType = 'CREDIT', string $status = 'COMPLETED'): void
    {
        Http::fake(function ($request) use ($actualType,$status) {
            if (! str_ends_with($request->url(),'/v2/payments') || $request['autocomplete'] !== true) {
                return Http::response(['errors'=>[['code'=>'BAD_REQUEST']]],400);
            }
            return Http::response(['payment'=>[
                'id'=>'square-public-1','reference_id'=>$request['reference_id'],'amount_money'=>$request['amount_money'],
                'location_id'=>$request['location_id'],'status'=>$status,'card_details'=>['card'=>['card_type'=>$actualType]],
            ]]);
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
        Http::assertSentCount(1);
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
        Http::assertSentCount(1);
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

    public function test_debit_payment_uses_reviewed_total_without_separate_capture_or_cancel(): void
    {
        $this->configure(); $this->fakeSquare('DEBIT');
        $this->postPublic('charge',$this->checkout('DEBIT'))->assertOk()->assertJson(['status'=>'received','fee'=>0,'total'=>10000]);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['autocomplete'] === true && $request['amount_money']['amount'] === 10000);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(),'/complete') || str_ends_with($request->url(),'/cancel'));
    }

    public function test_unexpected_authorization_is_retained_for_review_without_another_charge(): void
    {
        $this->configure(); $this->fakeSquare('CREDIT','APPROVED');
        $data = $this->checkout();
        $this->postPublic('charge',$data)->assertOk()->assertJson(['status'=>'review_required']);
        $this->postPublic('charge',$data)->assertOk()->assertJson(['status'=>'review_required']);
        $this->assertSame('square-public-1',PublicPayment::sole()->provider_payment_id);
        $this->assertDatabaseCount('public_payment_emails',0);
        Http::assertSentCount(1);
    }

    public function test_decline_logs_square_error_codes_without_payment_source_or_payer_details(): void
    {
        $this->configure(); $data = $this->checkout();
        Log::spy();
        Http::fake(fn () => Http::response(['errors'=>[[
            'category'=>'PAYMENT_METHOD_ERROR','code'=>'CARD_DECLINED','detail'=>'private provider detail',
        ]]],400));
        $this->postPublic('charge',$data)->assertOk()->assertJson(['status'=>'failed']);
        $this->assertDatabaseCount('public_payment_emails',0);
        Log::shouldHaveReceived('warning')->once()->with('Square public payment failed.', \Mockery::on(
            fn ($context) => $context['http_status'] === 400 && $context['payment_uuid'] === PublicPayment::sole()->uuid
                && $context['errors'] === [['category'=>'PAYMENT_METHOD_ERROR','code'=>'CARD_DECLINED']]
                && ! str_contains(json_encode($context),'test-source')
                && ! str_contains(json_encode($context),'jane@example.com')
        ));
    }

    public function test_square_server_error_is_uncertain_and_retry_does_not_charge_again(): void
    {
        $this->configure(); $data = $this->checkout();
        Http::fake(fn () => Http::response(['errors'=>[['code'=>'INTERNAL_SERVER_ERROR']]],500));
        $this->postPublic('charge',$data)->assertOk()->assertJson(['status'=>'review_required']);
        $this->postPublic('charge',$data)->assertOk()->assertJson(['status'=>'review_required']);
        Http::assertSentCount(1);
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
        Http::assertSentCount(1);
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
        Http::assertSentCount(1);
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

    public function test_public_fee_waiver_charges_base_only_and_leaves_client_fees_unchanged(): void
    {
        $this->configure();
        AppSetting::putMany(['public_payment_waive_fees'=>'1']);
        $this->fakeSquare();
        $this->postPublic('charge',$this->checkout())->assertOk()->assertJson(['status'=>'received','base'=>10000,'fee'=>0,'total'=>10000]);
        Http::assertSent(fn ($r) => $r['amount_money']['amount'] === 10000);
        $this->assertSame(0,PublicPayment::sole()->processing_fee_amount);
        $this->assertSame(320,app(\App\Services\SquareProcessingFee::class)->calculate(10000,'CREDIT'));
    }

    public function test_changing_public_waiver_requires_a_new_review_in_both_directions(): void
    {
        $this->configure();
        $data=$this->checkout();
        AppSetting::putMany(['public_payment_waive_fees'=>'1']);
        $this->postPublic('charge',$data)->assertUnprocessable();
        $data=$this->checkout();
        AppSetting::putMany(['public_payment_waive_fees'=>'0']);
        $this->postPublic('charge',$data)->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_admin_can_save_and_remove_waiver_with_notices_only_when_enabled(): void
    {
        $this->configure();
        $this->actingAs(User::factory()->create());
        $data=['enabled'=>'1','admin_email'=>'0','methods'=>['card'],'confirmation'=>'Thank you!','waive_fees'=>'1'];
        $this->put(route('admin.public-payments.settings'),$data)->assertSessionHasNoErrors();
        $this->assertSame('1',AppSetting::valueFor('public_payment_waive_fees'));
        $page=$this->get(route('admin.payment-methods.index'))->assertOk();
        $this->assertSame(2,substr_count($page->getContent(),'Processing fees are currently waived for public payments.'));
        unset($data['waive_fees']);
        $this->put(route('admin.public-payments.settings'),$data)->assertSessionHasNoErrors();
        $this->assertSame('0',AppSetting::valueFor('public_payment_waive_fees'));
        $this->get(route('admin.payment-methods.index'))->assertOk()->assertDontSee('Processing fees are currently waived for public payments.');
    }

    public function test_admin_general_payment_waiver_records_notice_emails_and_audit_once(): void
    {
        $this->configure();
        $this->get('/admin/take-payment/general')->assertRedirect('/admin/login');
        $admin = User::factory()->create();
        $this->actingAs($admin);
        $this->get('/admin/take-payment')->assertOk()->assertSee('Take General Payment');
        $token = $this->get('/admin/take-payment/general')->assertOk()->assertSee('Waive processing fee')->assertSee('admin-sidebar')->assertSee('admin-topbar')->viewData('token');
        $input = ['token'=>$token, 'amount'=>'100.00', 'payer_name'=>'Jane Doe', 'payer_email'=>'jane@example.com',
            'purpose'=>'General deposit', 'card_type'=>'CREDIT'];
        $this->postJson('/admin/take-payment/general/quote', $input)->assertOk()->assertJson(['fee'=>320]);
        $quote = $this->postJson('/admin/take-payment/general/quote', $input + ['waive_processing_fee'=>true])
            ->assertOk()->assertJson(['fee'=>0, 'total'=>10000])->json('quote');
        $this->postPublic('charge', ['token'=>$token, 'quote'=>$quote, 'source_id'=>'test-source'])->assertUnprocessable();
        $this->fakeSquare();
        $charge = ['token'=>$token, 'quote'=>$quote, 'source_id'=>'test-source'];
        $this->postJson('/admin/take-payment/general/charge', $charge)->assertOk()->assertJson(['status'=>'received','fee'=>0]);
        $this->postJson('/admin/take-payment/general/charge', $charge)->assertOk();
        Http::assertSentCount(1);
        $this->assertDatabaseCount('public_payments', 1);
        $this->assertDatabaseCount('public_payment_emails', 2);
        $this->assertDatabaseHas('admin_notices', ['type'=>'public_payment_received']);
        $this->assertDatabaseHas('audit_logs', ['event'=>'payment.admin_general_initiated','actor_user_id'=>$admin->id]);
        $this->actingAs(User::factory()->create());
        $this->postJson('/admin/take-payment/general/status', ['token'=>$token])->assertUnprocessable();
    }

    public function test_public_caller_cannot_request_admin_fee_waiver(): void
    {
        $this->configure();
        $page = $this->get($this->origin.'/pay/')->assertOk()->assertDontSee('Waive processing fee');
        $this->postPublic('quote', ['token'=>$page->viewData('token'), 'amount'=>'100.00',
            'payer_name'=>'Jane Doe','payer_email'=>'jane@example.com','purpose'=>'Deposit',
            'card_type'=>'CREDIT','waive_processing_fee'=>true])->assertOk()->assertJson(['fee'=>320]);
    }


    private function reservationFixture(string $option = 'cash'): array
    {
        return ['property_id'=>172,'parcel'=>'30477211','description'=>'Salome property','purchase_option'=>$option,
            'price'=>599000,'down_payment'=>99900,'document_fee'=>44900,'amount'=>144800];
    }
    private ?array $reservationResponse = null;
    private function fakeReservation(array $details): void
    {
        $this->reservationResponse = $details;
        Http::fake([
            'mohavedeals.com/site/reservationDetails*'=>fn () => Http::response($this->reservationResponse ?? [], $this->reservationResponse ? 200 : 422),
            '*/v2/payments'=>function ($request) {
                return Http::response(['payment'=>['id'=>'reservation-square-1','reference_id'=>$request['reference_id'],
                    'amount_money'=>$request['amount_money'],'location_id'=>$request['location_id'],'status'=>'COMPLETED',
                    'card_details'=>['card'=>['card_type'=>'DEBIT']]]]);
            },
        ]);
    }
    private function reservationQuote(string $option = 'cash'): array
    {
        $token = $this->get($this->origin.'/pay/?property_id=172&purchase_option='.$option)->assertOk()->viewData('token');
        $data = ['token'=>$token,'amount'=>'1448.00','payer_name'=>'Jane Doe','payer_email'=>'jane@example.com',
            'purpose'=>'Client supplied text must not replace reservation details','card_type'=>'DEBIT'];
        $quote = $this->postPublic('quote',$data)->assertOk()->json('quote');
        return ['token'=>$token,'quote'=>$quote,'source_id'=>'test-source'];
    }
    public function test_reservation_details_are_locked_saved_and_in_admin_email_but_receipt_is_customer_only(): void
    {
        $this->configure();
        $details = $this->reservationFixture('payments'); $this->fakeReservation($details);
        $page = $this->get($this->origin.'/pay/?property_id=172&purchase_option=payments')->assertOk()
            ->assertSee('Reserve this property')->assertSee('1448.00')->assertSee('30477211')->assertSee('data-reservation-locked',false)
            ->assertSee('Include this reference')->assertDontSee('landpay.mohavedeals.com');
        $data = $this->reservationQuote('payments');
        $this->postPublic('charge',$data)->assertOk()->assertJson(['status'=>'received','base'=>144800,'fee'=>0]);
        $this->postPublic('charge',$data)->assertOk();
        $payment = PublicPayment::sole();
        $this->assertSame($details,$payment->reservation);
        $this->assertStringContainsString('listing #172; parcel 30477211; Payment plan',$payment->purpose);
        $admin = (new PublicPaymentMail($payment,'admin'))->render();
        $receipt = (new PublicPaymentMail($payment,'payer'))->render();
        foreach (['Salome property','172','30477211','Payment plan','999.00','449.00'] as $text) {
            $this->assertStringContainsString($text,$admin);
            $this->assertStringContainsString($text,$receipt);
        }
        foreach (['landpay','/admin/','Square payment:','Environment:','View payment details'] as $text) {
            $this->assertStringNotContainsString($text,$receipt);
        }
        $this->assertStringContainsString('We will follow up with you to confirm the details.',$receipt);
        $this->assertStringContainsString('30477211',view('admin.public-payments.reservation-details',compact('payment'))->render());
        $this->assertDatabaseCount('public_payments',1);
        $this->assertDatabaseCount('public_payment_emails',2);
        Http::assertSentCount(5); // page, checkout page, quote, charge validation, one Square charge
    }
    public function test_reservation_rejects_changed_amount_and_unavailable_property_before_charging(): void
    {
        $this->configure(); $this->fakeReservation($this->reservationFixture());
        $data = $this->reservationQuote();
        $this->postPublic('quote',['token'=>$data['token'],'amount'=>'648.00','payer_name'=>'Jane',
            'payer_email'=>'jane@example.com','purpose'=>'Test','card_type'=>'DEBIT'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->reservationResponse = null;
        $this->postPublic('charge',$data)->assertUnprocessable()->assertJsonValidationErrors('reservation');
        $this->assertDatabaseCount('public_payments',0);
        Http::assertNotSent(fn ($request) => str_contains($request->url(),'squareup.com'));
    }
    public function test_reservation_requires_review_again_when_property_price_changes(): void
    {
        $this->configure(); $details=$this->reservationFixture(); $this->fakeReservation($details);
        $data=$this->reservationQuote();
        $details['down_payment']=109900; $details['amount']=154800;
        $this->reservationResponse = $details;
        $this->postPublic('charge',$data)->assertUnprocessable()->assertJsonValidationErrors('reservation');
        $this->assertDatabaseCount('public_payments',0);
    }
    public function test_invalid_or_unavailable_reservation_never_falls_back_to_general_payment(): void
    {
        $this->configure(); Http::fake(['*'=>Http::response([],422)]);
        $this->get($this->origin.'/pay/?property_id=172&purchase_option=cash')->assertUnprocessable()->assertSee('Property reservation unavailable')->assertDontSee('public-payment-form');
        $this->get($this->origin.'/pay/?property_id=172&purchase_option=other')->assertUnprocessable();
        $this->get($this->origin.'/pay/?purchase_option=cash')->assertUnprocessable();
        $this->assertDatabaseCount('public_payments',0);
    }
}
