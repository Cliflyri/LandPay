<?php
namespace Tests\Feature\Payments;
use App\Mail\PublicPaymentMail;
use App\Models\{AdminNotice, AppSetting, PublicPayment, PublicPaymentAction, PublicPaymentEmail, User};
use App\Services\{PublicPaymentActionService, PublicPaymentService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http, Mail};
use Illuminate\Support\Str;
use Tests\TestCase;

class PublicPaymentActionsTest extends TestCase
{
    use RefreshDatabase;
    private function payment(): PublicPayment
    {
        AppSetting::putEncrypted('square_api_secret','secret');
        Http::preventStrayRequests(); Mail::fake();
        $this->actingAs(User::factory()->create());
        return PublicPayment::create([
            'uuid'=>(string)Str::uuid(),'payer_name'=>'Jane Doe','payer_email'=>'jane@example.com','purpose'=>'Test',
            'base_amount'=>10000,'processing_fee_amount'=>320,'amount'=>10320,'card_type'=>'CREDIT','fee_rules'=>[],
            'environment'=>'sandbox','location_id'=>'LOCATION','status'=>'received','provider_payment_id'=>'square-payment',
        ]);
    }
    private function provider(PublicPayment $p, string $status = 'COMPLETED'): array
    {
        return ['id'=>$p->provider_payment_id,'reference_id'=>$p->uuid,'location_id'=>$p->location_id,
            'amount_money'=>['amount'=>$p->amount,'currency'=>'USD'],'status'=>$status,'source_type'=>'CARD',
            'refunded_money'=>['amount'=>0,'currency'=>'USD'],'version_token'=>'payment-version','created_at'=>now()->toIso8601String()];
    }
    private function refund(PublicPayment $p, string $status): array
    {
        return ['id'=>'refund-1','payment_id'=>$p->provider_payment_id,'location_id'=>$p->location_id,
            'amount_money'=>['amount'=>$p->amount,'currency'=>'USD'],'status'=>$status];
    }
    private function act(PublicPayment $p, string $type)
    {
        return $this->post(route('admin.public-payments.action',[$p,$type]),[
            'reason'=>'Customer request','confirmation'=>strtoupper($type),
        ]);
    }
    public function test_detail_only_shows_currently_eligible_action_and_hides_actions_on_outage(): void
    {
        $p=$this->payment();
        foreach (['APPROVED'=>'cancel','COMPLETED'=>'refund','CANCELED'=>null] as $status=>$action) {
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::fake(fn () => Http::response(['payment'=>$this->provider($p,$status)]));
            $response=$this->get(route('admin.public-payments.show',$p))->assertOk();
            $this->assertSame($action,$response->viewData('availableAction'));
            if ($action) $response->assertSee('Type '.strtoupper($action).' to confirm')->assertSee('data-bs-target="#public-payment-action"',false);
            Http::assertSentCount(1);
            Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
        }
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => Http::response([],503));
        $this->get(route('admin.public-payments.show',$p))->assertOk()->assertSee('Square status is unavailable')->assertViewHas('availableAction',null);
    }
    public function test_confirmation_and_admin_login_are_required_before_any_square_request(): void
    {
        $p=$this->payment();
        $this->post(route('admin.public-payments.action',[$p,'refund']),['reason'=>'Test','confirmation'=>'cancel'])
            ->assertSessionHasErrors('confirmation');
        Http::assertNothingSent();
        auth()->logout();
        $this->act($p,'refund')->assertRedirect('/admin/login');
        Http::assertNothingSent();
        $this->assertDatabaseCount('public_payment_actions',0);
    }
    public function test_cancel_records_admin_and_resolves_notice_without_duplicate_request(): void
    {
        $p=$this->payment();
        $p->update(['status'=>'review_required']);
        AdminNotice::create(['public_payment_id'=>$p->id,'type'=>'public_payment_review','title'=>'Review','message'=>'Review']);
        Http::fake(fn ($r) => Http::response(['payment'=>$this->provider($p,$r->method()==='GET' ? 'APPROVED' : 'CANCELED')]));
        $this->act($p,'cancel')->assertSessionHas('success');
        $this->act($p,'cancel')->assertSessionHas('success');
        $action=PublicPaymentAction::sole();
        $this->assertSame('completed',$action->status);
        $this->assertSame(auth()->id(),$action->user_id);
        $this->assertSame('Customer request',$action->reason);
        $this->assertSame('canceled',$p->fresh()->status);
        $this->assertNotNull(AdminNotice::where('type','public_payment_review')->sole()->dismissed_at);
        $this->assertDatabaseCount('public_payment_emails',0);
        $this->assertCount(1,Http::recorded(fn ($r) => $r->method()==='POST'));
        Http::assertSent(fn ($r) => str_ends_with($r->url(),'/cancel') && $r->body()==='{}');
        app(PublicPaymentService::class)->reconcile($p,$this->provider($p,'APPROVED'));
        $this->assertSame('canceled',$p->fresh()->status);
    }
    public function test_stale_cancel_button_does_not_cancel_completed_payment(): void
    {
        $p=$this->payment();
        Http::fake(fn () => Http::response(['payment'=>$this->provider($p)]));
        $this->act($p,'cancel')->assertSessionHasErrors('action');
        Http::assertNotSent(fn ($r) => $r->method()!=='GET');
        $this->assertDatabaseCount('public_payment_actions',0);
    }
    public function test_refund_sends_immediate_request_receipt_and_separate_completion_confirmation(): void
    {
        $p=$this->payment();
        Http::fake(fn ($r) => Http::response($r->method()==='GET'
            ? ['payment'=>$this->provider($p)] : ['refund'=>$this->refund($p,'PENDING')]));
        $this->act($p,'refund')->assertSessionHas('warning');
        $this->act($p,'refund')->assertSessionHas('warning');
        $action=PublicPaymentAction::sole();
        $this->assertSame('pending',$action->status);
        $this->assertSame('refund_pending',$p->fresh()->status);
        $this->assertDatabaseCount('public_payment_emails',1);
        Mail::assertSent(PublicPaymentMail::class, fn ($mail) => $mail->audience === 'refund_req');
        $this->assertSame('sent',PublicPaymentEmail::where('audience','refund_req')->sole()->status);
        $this->assertStringContainsString('Refund requested',(new PublicPaymentMail($p->fresh(),'refund_req'))->render());
        $this->assertCount(1,Http::recorded(fn ($r) => $r->method()==='POST'));
        Http::assertSent(fn ($r) => $r->method()==='POST' && $r['amount_money']['amount']===10320
            && $r['idempotency_key']===$action->uuid && $r['payment_version_token']==='payment-version');

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => Http::response(['refund'=>$this->refund($p,'COMPLETED')]));
        $action->update(['updated_at'=>now()->subMinutes(2)]);
        $this->artisan('public-payments:process')->assertSuccessful();
        $this->artisan('public-payments:process')->assertSuccessful();
        $this->assertSame('completed',$action->fresh()->status);
        $this->assertSame('refunded',$p->fresh()->status);
        $this->assertDatabaseCount('public_payment_emails',2);
        $this->assertSame('refund',PublicPaymentEmail::where('audience','refund')->sole()->audience);
        Mail::assertSent(PublicPaymentMail::class,2);
        $this->assertStringContainsString('Payment refunded',(new PublicPaymentMail($p->fresh(),'refund'))->render());
        $this->assertSame(1,AdminNotice::where('type','public_payment_refund_completed')->count());
        Http::assertSentCount(1);
        app(PublicPaymentService::class)->reconcile($p,$this->provider($p));
        $this->assertSame('refunded',$p->fresh()->status);
        $this->assertDatabaseCount('public_payment_emails',2);
    }
    public function test_acceptance_email_failure_uses_outbox_retry_without_another_refund(): void
    {
        $p=$this->payment();
        $mailFake=Mail::getFacadeRoot();
        Http::fake(fn ($r) => Http::response($r->method()==='GET'
            ? ['payment'=>$this->provider($p)] : ['refund'=>$this->refund($p,'PENDING')]));
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('Mail unavailable'));
        $this->act($p,'refund')->assertSessionHas('warning');
        $this->assertSame('pending',PublicPaymentAction::sole()->status);
        $this->assertSame('refund_pending',$p->fresh()->status);
        $email=PublicPaymentEmail::where('audience','refund_req')->sole();
        $this->assertSame('failed',$email->status);
        Mail::swap($mailFake);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => throw new \RuntimeException('No Square request expected'));
        $email->update(['updated_at'=>now()->subMinutes(6)]);
        $this->artisan('public-payments:process')->assertSuccessful();
        $this->assertSame('sent',$email->fresh()->status);
        Mail::assertSent(PublicPaymentMail::class,1);
        Http::assertNothingSent();
    }

    public function test_lost_refund_response_reuses_saved_idempotency_key_and_exact_body(): void
    {
        $p=$this->payment(); $bodies=[];
        Http::fake(function ($r) use ($p,&$bodies) {
            if ($r->method()==='GET') return Http::response(['payment'=>$this->provider($p)]);
            $bodies[]=$r->body();
            throw new \Illuminate\Http\Client\ConnectionException('timeout');
        });
        $this->act($p,'refund')->assertSessionHas('warning');
        $this->act($p,'refund')->assertSessionHas('warning');
        $action=PublicPaymentAction::sole();
        $this->assertSame('unknown',$action->status);
        $this->assertCount(1,$bodies);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function ($r) use ($p,&$bodies) {
            $bodies[]=$r->body();
            return Http::response(['refund'=>$this->refund($p,'COMPLETED')]);
        });
        app(PublicPaymentActionService::class)->refresh($action);
        $this->assertCount(2,$bodies);
        $this->assertSame($bodies[0],$bodies[1]);
        $this->assertSame('refunded',$p->fresh()->status);
        $this->assertDatabaseCount('public_payment_actions',1);
    }
    public function test_existing_external_refund_and_mismatched_payment_block_new_refund(): void
    {
        $p=$this->payment();
        foreach ([
            ['refund_ids'=>['external-refund']],
            ['refunded_money'=>['amount'=>1,'currency'=>'USD']],
            ['amount_money'=>['amount'=>1,'currency'=>'USD']],
            ['created_at'=>now()->subYears(2)->toIso8601String()],
        ] as $changes) {
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::fake(fn () => Http::response(['payment'=>array_replace($this->provider($p),$changes)]));
            $this->act($p,'refund');
            Http::assertNotSent(fn ($r) => $r->method()!=='GET');
            $this->assertDatabaseCount('public_payment_actions',0);
        }
    }
    public function test_rejected_refund_records_failure_without_receipt_or_repeat_submission(): void
    {
        $p=$this->payment();
        Http::fake(fn ($r) => $r->method()==='GET' ? Http::response(['payment'=>$this->provider($p)])
            : Http::response(['errors'=>[['code'=>'REFUND_DECLINED']]],400));
        $this->act($p,'refund')->assertSessionHas('warning');
        $this->act($p,'refund')->assertSessionHas('warning');
        $this->assertSame('failed',PublicPaymentAction::sole()->status);
        $this->assertSame('received',$p->fresh()->status);
        $this->assertDatabaseCount('public_payment_emails',0);
        $this->assertCount(1,Http::recorded(fn ($r) => $r->method()==='POST'));
    }
    public function test_mismatched_refund_response_is_never_reported_as_completed(): void
    {
        $p=$this->payment();
        Http::fake(fn ($r) => $r->method()==='GET' ? Http::response(['payment'=>$this->provider($p)])
            : Http::response(['refund'=>array_replace($this->refund($p,'COMPLETED'),['payment_id'=>'another-payment'])]));
        $this->act($p,'refund')->assertSessionHas('warning');
        $this->assertSame('unknown',PublicPaymentAction::sole()->status);
        $this->assertSame('received',$p->fresh()->status);
        $this->assertDatabaseCount('public_payment_emails',0);
    }
    public function test_exhausted_unknown_refund_does_not_resubmit_or_block_pending_refund_checks(): void
    {
        $p=$this->payment();
        $p->actions()->create([
            'uuid'=>(string)Str::uuid(),'type'=>'refund','user_id'=>auth()->id(),'admin_name'=>'Admin',
            'amount'=>$p->amount,'reason'=>'Test','status'=>'unknown','attempts'=>5,'updated_at'=>now()->subMinutes(2),
        ]);
        Http::fake(fn () => throw new \RuntimeException('No HTTP request expected'));
        $this->artisan('public-payments:process')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame('unknown',PublicPaymentAction::sole()->status);
    }

}
