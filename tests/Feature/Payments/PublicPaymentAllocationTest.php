<?php
namespace Tests\Feature\Payments;

use App\Enums\PaymentAllocationType;
use App\Models\{Client, Payment, PaymentPlan, PaymentPlanBillingTerm, PublicPayment, PublicPaymentAction, User};
use App\Services\{ContractOpeningService, FinancialBalanceService, MonthlyInvoiceService, PaymentPlanMembershipService, PaymentService, PublicPaymentActionService, PublicPaymentAllocationService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http, Mail};
use Illuminate\Support\Str;
use Tests\TestCase;

class PublicPaymentAllocationTest extends TestCase
{
    use RefreshDatabase;

    private function setupPayment(): array
    {
        $this->travelTo(now()->setDate(2026, 12, 3));
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Mail::fake();
        // Payment predates both the client record and the plan's effective start.
        $public = PublicPayment::create([
            'uuid'=>(string)Str::uuid(), 'payer_name'=>'New client', 'payer_email'=>'new@example.com', 'purpose'=>'Deposit',
            'base_amount'=>10000, 'processing_fee_amount'=>320, 'amount'=>10320, 'card_type'=>'CREDIT', 'fee_rules'=>[],
            'environment'=>'sandbox', 'location_id'=>'LOCATION', 'status'=>'received',
            'provider_payment_id'=>'square-'.Str::uuid(), 'received_at'=>'2026-07-01 12:00:00',
        ]);
        [$user, $plan, $invoice] = $this->activePlanWithInvoice();
        $client = $plan->memberships()->firstOrFail()->client;
        $this->actingAs($user);
        Http::fake(fn () => Http::response(['payment'=>$this->provider($public)]));
        return [$public, $user, $plan, $client, $invoice];
    }

    private function provider(PublicPayment $p): array
    {
        return ['id'=>$p->provider_payment_id, 'reference_id'=>$p->uuid, 'location_id'=>$p->location_id,
            'amount_money'=>['amount'=>$p->amount, 'currency'=>'USD'], 'status'=>'COMPLETED', 'source_type'=>'CARD'];
    }

    private function applyPayment(PublicPayment $p, PaymentPlan $plan, Client $client, array $extra = [])
    {
        return $this->post(route('admin.public-payments.apply.store', $p),
            array_replace(['plan'=>$plan->id, 'client_id'=>$client->id, 'overpayment_disposition'=>'principal', 'confirm'=>'1', 'amount'=>number_format($p->base_amount/100, 2, '.', ''), 'request_key'=>$p->uuid], $extra));
    }

    private function refund(PublicPayment $p, string $status): array
    {
        return ['id'=>'refund-'.$p->id, 'payment_id'=>$p->provider_payment_id, 'location_id'=>$p->location_id,
            'amount_money'=>['amount'=>$p->amount, 'currency'=>'USD'], 'status'=>$status];
    }

    public function test_retroactive_allocation_uses_existing_search_and_posts_base_and_fee_once_without_notifications(): void
    {
        [$p, $admin, $plan, $client, $invoice] = $this->setupPayment();
        $balance = app(FinancialBalanceService::class)->invoiceBalance($invoice);
        $this->get(route('admin.public-payments.apply.create', $p))->assertOk()
            ->assertSee('Apply public payment to a plan')->assertSee($client->email)->assertSee($plan->plan_number);
        $this->get(route('admin.public-payments.apply.create', [$p, 'plan'=>$plan->id, 'client_id'=>$client->id]))
            ->assertOk()->assertSee('Allocation preview')->assertSee('$100.00')->assertSee('$3.20');
        $this->applyPayment($p, $plan, $client)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->applyPayment($p, $plan, $client)->assertSessionHasNoErrors();
        $posted = $p->fresh()->planPayment;
        $this->assertSame(10320, $posted->gross_amount);
        $this->assertSame(320, (int)$posted->allocations->where('allocation_type', PaymentAllocationType::ProcessingFee)->sum('amount'));
        $this->assertSame('2026-07-01', $posted->received_date->toDateString());
        $this->assertSame($balance - 10000, app(FinancialBalanceService::class)->invoiceBalance($invoice));
        $this->assertSame($admin->id, $p->fresh()->applied_by_user_id);
        $this->assertNotNull($p->fresh()->applied_at);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('public_payment_emails', 0);
        $this->assertDatabaseCount('admin_notices', 0);
        Mail::assertNothingSent();
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
        $this->get(route('admin.public-payments.show', $p))->assertOk()->assertSee('Applied to plan');
        $this->get(route('admin.payments.show', $posted))->assertOk()
            ->assertSee('View public payment / refund')->assertDontSee('Edit payment details')->assertDontSee('Cancellation reason');
    }

    public function test_confirmation_membership_status_and_second_plan_are_enforced(): void
    {
        [$p, $admin, $plan, $client] = $this->setupPayment();
        $this->applyPayment($p, $plan, $client, ['confirm'=>null])->assertSessionHasErrors('confirm');
        $this->applyPayment($p, $plan, $client, ['client_id'=>999999])->assertSessionHasErrors('plan');
        $plan->update(['status'=>'draft']);
        $this->applyPayment($p, $plan, $client)->assertSessionHasErrors('plan');
        $plan->update(['status'=>'active']);
        $this->applyPayment($p, $plan, $client)->assertSessionHasNoErrors();
        $this->applyPayment($p, $plan, $client, ['plan'=>999999])->assertSessionHasErrors('payment');
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_unreceived_and_refunding_payments_cannot_be_applied(): void
    {
        [$p, $admin, $plan, $client] = $this->setupPayment();
        foreach (['processing', 'review_required', 'failed', 'canceled', 'refunded'] as $status) {
            $p->update(['status'=>$status]);
            $this->applyPayment($p, $plan, $client)->assertSessionHasErrors('payment');
        }
        $p->update(['status'=>'received']);
        $action = $p->actions()->create(['uuid'=>(string)Str::uuid(), 'type'=>'refund', 'user_id'=>$admin->id,
            'admin_name'=>$admin->name, 'amount'=>$p->amount, 'reason'=>'Test', 'status'=>'pending']);
        foreach (['pending', 'unknown', 'processing', 'completed'] as $status) {
            $action->update(['status'=>$status]);
            $this->applyPayment($p, $plan, $client)->assertSessionHasErrors('payment');
        }
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_square_outage_and_external_refund_block_allocation_without_any_charge(): void
    {
        [$p, $admin, $plan, $client] = $this->setupPayment();
        foreach ([null, ['status'=>'APPROVED'], ['refund_ids'=>['external']], ['amount_money'=>['amount'=>1, 'currency'=>'USD']]] as $changes) {
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::fake(fn () => $changes === null ? Http::response([], 503)
                : Http::response(['payment'=>array_replace($this->provider($p), $changes)]));
            $this->applyPayment($p, $plan, $client)->assertSessionHasErrors('payment');
            Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
        }
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_future_credit_option_and_manual_edit_or_reversal_protection(): void
    {
        [$p, $admin, $plan, $client] = $this->setupPayment();
        $p->update(['base_amount'=>100000, 'amount'=>100320]);
        $this->applyPayment($p, $plan, $client, ['overpayment_disposition'=>'next_invoice_credit'])->assertSessionHasNoErrors();
        $posted = $p->fresh()->planPayment;
        $this->assertSame(47500, (int)$posted->allocations->where('allocation_type', PaymentAllocationType::ClientCredit)->sum('amount'));
        $this->post(route('admin.payments.reverse', $posted), ['reason'=>'Bypass'])->assertSessionHasErrors('payment');
        $this->put(route('admin.payments.update', $posted), ['payment_method'=>'cash'])->assertSessionHasErrors('payment');
        $this->assertFalse($posted->financialTransaction->reversedBy()->exists());
        $this->assertSame('card', $posted->fresh()->payment_method->value);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn ($r) => Http::response($r->method() === 'GET'
            ? ['payment'=>$this->provider($p)] : ['refund'=>$this->refund($p, 'COMPLETED')]));
        app(PublicPaymentActionService::class)->execute($p->fresh(), 'refund', $admin, 'Refund credit');
        $this->assertSame(0, app(FinancialBalanceService::class)->clientCredit($plan));
        $this->assertNotNull($p->fresh()->plan_reversed_at);
    }

    public function test_accepted_pending_refund_reverses_immediately_and_completion_does_not_reverse_again(): void
    {
        [$p, $admin, $plan, $client, $invoice] = $this->setupPayment();
        $balances = app(FinancialBalanceService::class);
        $before = [$balances->invoiceBalance($invoice), $balances->contractBalance($plan)];
        $this->applyPayment($p, $plan, $client)->assertSessionHasNoErrors();
        $posted = $p->fresh()->planPayment;
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn ($r) => Http::response($r->method() === 'GET'
            ? ['payment'=>$this->provider($p)] : ['refund'=>$this->refund($p, 'PENDING')]));
        $action = app(PublicPaymentActionService::class)->execute($p->fresh(), 'refund', $admin, 'Requested');
        $this->assertSame('pending', $action->status);
        $this->assertDatabaseHas('admin_notices', ['type'=>'public_payment_plan_reversed']);
        $this->assertTrue($posted->financialTransaction->reversedBy()->exists());
        $this->assertNotNull($p->fresh()->plan_reversed_at);
        $this->assertSame('refund_pending', $p->fresh()->status);
        $this->assertSame($before, [$balances->invoiceBalance($invoice), $balances->contractBalance($plan)]);
        Mail::assertSent(\App\Mail\PublicPaymentMail::class, fn ($mail) => $mail->audience === 'refund_req');
        app(\App\Services\PublicPaymentService::class)->reconcile($p, $this->provider($p));
        $this->assertSame('refund_pending', $p->fresh()->status);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => Http::response(['refund'=>$this->refund($p, 'COMPLETED')]));
        app(PublicPaymentActionService::class)->refresh($action);
        app(PublicPaymentActionService::class)->refresh($action->fresh());
        $this->assertSame('refunded', $p->fresh()->status);
        $this->applyPayment($p, $plan, $client)->assertSessionHasErrors('payment');
        $this->assertDatabaseCount('payments', 1);
        $this->assertNotNull($p->fresh()->plan_reversed_at);
        $this->assertSame(1, $posted->financialTransaction->reversedBy()->count());
        $this->assertSame($before, [$balances->invoiceBalance($invoice), $balances->contractBalance($plan)]);
        $notice = \App\Models\AdminNotice::where('type', 'public_payment_plan_reversed')->sole();
        $this->assertSame($client->id, $notice->client_id);
        $this->assertSame($plan->id, $notice->payment_plan_id);
        foreach (['open', 'all'] as $view) {
            $this->get(route('admin.notices.index', ['view'=>$view]))->assertOk()
                ->assertSee(route('admin.clients.show', $client), false)
                ->assertSee(route('admin.plans.show', $plan), false)
                ->assertSee(route('admin.payments.show', $posted), false)
                ->assertSee(route('admin.public-payments.show', $p), false);
        }
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_failed_ledger_reversal_preserves_completed_refund_and_retries_without_square_request(): void
    {
        [$p, $admin, $plan, $client] = $this->setupPayment();
        $this->applyPayment($p, $plan, $client)->assertSessionHasNoErrors();
        $posted = $p->fresh()->planPayment;
        $this->mock(PaymentService::class, fn ($mock) => $mock->shouldReceive('reverse')->once()->andThrow(new \RuntimeException('Accounting unavailable')));
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn ($r) => Http::response($r->method() === 'GET'
            ? ['payment'=>$this->provider($p)] : ['refund'=>$this->refund($p, 'COMPLETED')]));
        $action = app(PublicPaymentActionService::class)->execute($p->fresh(), 'refund', $admin, 'Requested');
        $this->assertSame('completed', $action->status);
        $this->assertSame('refunded', $p->fresh()->status);
        $this->assertNotNull($p->fresh()->plan_reversal_error);
        $this->assertFalse($posted->financialTransaction->reversedBy()->exists());
        $this->assertDatabaseHas('admin_notices', ['public_payment_id'=>$p->id, 'type'=>'public_payment_plan_reversal', 'dismissed_at'=>null]);
        $this->app->forgetInstance(PaymentService::class);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => throw new \RuntimeException('No Square request expected'));
        $this->artisan('public-payments:process')->assertSuccessful();
        $this->artisan('public-payments:process')->assertSuccessful();
        $this->assertNotNull($p->fresh()->plan_reversed_at);
        $this->assertNull($p->fresh()->plan_reversal_error);
        $this->assertSame(1, \App\Models\AdminNotice::where('type', 'public_payment_plan_reversed')->count());
        $this->assertNotNull(\App\Models\AdminNotice::where('type', 'public_payment_plan_reversal')->sole()->dismissed_at);
        $this->assertSame(1, $posted->financialTransaction->reversedBy()->count());
        Http::assertNothingSent();
    }

    public function test_refund_failure_after_acceptance_keeps_plan_reversed_and_alerts_admin(): void
    {
        foreach (['FAILED', 'REJECTED'] as $failure) {
            [$p, $admin, $plan, $client] = $this->setupPayment();
            $this->applyPayment($p, $plan, $client)->assertSessionHasNoErrors();
            $posted = $p->fresh()->planPayment;
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::fake(fn ($r) => Http::response($r->method() === 'GET'
                ? ['payment'=>$this->provider($p)] : ['refund'=>$this->refund($p, 'PENDING')]));
            $action = app(PublicPaymentActionService::class)->execute($p->fresh(), 'refund', $admin, 'Requested');
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::fake(fn () => Http::response(['refund'=>$this->refund($p, $failure)]));
            app(PublicPaymentActionService::class)->refresh($action);
            $this->assertSame('refund_failed', $p->fresh()->status);
            $this->assertSame(1, $posted->financialTransaction->reversedBy()->count());
            $this->assertDatabaseHas('admin_notices', ['public_payment_id'=>$p->id, 'title'=>'Refund failed - action required', 'dismissed_at'=>null]);
            $this->assertDatabaseMissing('public_payment_emails', ['public_payment_id'=>$p->id, 'audience'=>'refund']);
            app(\App\Services\PublicPaymentService::class)->reconcile($p, $this->provider($p));
            $this->assertSame('refund_failed', $p->fresh()->status);
            $this->applyPayment($p, $plan, $client)->assertSessionHasErrors('payment');
            Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
        }
    }

    public function test_unconfirmed_or_rejected_request_does_not_reverse_plan(): void
    {
        [$p, $admin, $plan, $client] = $this->setupPayment();
        $this->applyPayment($p, $plan, $client)->assertSessionHasNoErrors();
        $posted = $p->fresh()->planPayment;
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function ($r) use ($p) {
            if ($r->method() === 'GET') return Http::response(['payment'=>$this->provider($p)]);
            throw new \Illuminate\Http\Client\ConnectionException('timeout');
        });
        $action = app(PublicPaymentActionService::class)->execute($p->fresh(), 'refund', $admin, 'Requested');
        $this->assertSame('unknown', $action->status);
        $this->assertSame('received', $p->fresh()->status);
        $this->assertFalse($posted->financialTransaction->reversedBy()->exists());
        Mail::assertNothingSent();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => Http::response(['errors'=>[['code'=>'REFUND_DECLINED']]], 400));
        app(PublicPaymentActionService::class)->refresh($action);
        $this->assertSame('failed', $action->fresh()->status);
        $this->assertSame('received', $p->fresh()->status);
        $this->assertFalse($posted->financialTransaction->reversedBy()->exists());
        Mail::assertNothingSent();
    }

    public function test_pending_reversal_failure_retries_accounting_even_after_refund_lookup_outage(): void
    {
        [$p, $admin, $plan, $client] = $this->setupPayment();
        $this->applyPayment($p, $plan, $client)->assertSessionHasNoErrors();
        $posted = $p->fresh()->planPayment;
        $this->mock(PaymentService::class, fn ($mock) => $mock->shouldReceive('reverse')->once()->andThrow(new \RuntimeException('Accounting unavailable')));
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn ($r) => Http::response($r->method() === 'GET'
            ? ['payment'=>$this->provider($p)] : ['refund'=>$this->refund($p, 'PENDING')]));
        $action = app(PublicPaymentActionService::class)->execute($p->fresh(), 'refund', $admin, 'Requested');
        $this->assertSame('pending', $action->status);
        $this->assertSame('refund_pending', $p->fresh()->status);
        $this->assertNotNull($p->fresh()->plan_reversal_error);
        $this->app->forgetInstance(PaymentService::class);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => Http::response([], 503));
        app(PublicPaymentActionService::class)->refresh($action);
        $this->assertSame('unknown', $action->fresh()->status);
        $this->assertSame('refund_pending', $p->fresh()->status);
        $this->assertNotNull($p->fresh()->plan_reversed_at);
        $this->assertSame(1, $posted->financialTransaction->reversedBy()->count());
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
        Mail::assertSent(\App\Mail\PublicPaymentMail::class, 1);
    }

    public function test_existing_pending_refund_is_upgraded_on_next_check_without_resubmission(): void
    {
        [$p, $admin, $plan, $client] = $this->setupPayment();
        $this->applyPayment($p, $plan, $client)->assertSessionHasNoErrors();
        $action = $p->actions()->create([
            'uuid'=>(string)Str::uuid(), 'type'=>'refund', 'user_id'=>$admin->id, 'admin_name'=>$admin->name,
            'amount'=>$p->amount, 'reason'=>'Old pending refund', 'status'=>'pending', 'provider_refund_id'=>'refund-'.$p->id,
        ]);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => Http::response(['refund'=>$this->refund($p, 'PENDING')]));
        app(PublicPaymentActionService::class)->refresh($action);
        app(PublicPaymentActionService::class)->refresh($action->fresh());
        $this->assertSame('refund_pending', $p->fresh()->status);
        $this->assertNotNull($p->fresh()->plan_reversed_at);
        $this->assertSame(1, $p->fresh()->planPayment->financialTransaction->reversedBy()->count());
        Mail::assertSent(\App\Mail\PublicPaymentMail::class, 1);
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_allocation_requires_admin_login(): void
    {
        [$p, $admin, $plan, $client] = $this->setupPayment();
        auth()->logout();
        $this->get(route('admin.public-payments.apply.create', $p))->assertRedirect('/admin/login');
        $this->applyPayment($p, $plan, $client)->assertRedirect('/admin/login');
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_applied_payment_notice_can_be_dismissed_from_details(): void
    {
        [$payment, $admin, $plan, $client] = $this->setupPayment();
        $this->applyPayment($payment, $plan, $client)->assertSessionHasNoErrors();
        $notice = \App\Models\AdminNotice::create(['public_payment_id'=>$payment->id,
            'type'=>'public_payment_received', 'title'=>'This payment notice', 'message'=>'Payment received']);
        $unrelated = \App\Models\AdminNotice::create(['type'=>'unrelated', 'title'=>'Unrelated notice', 'message'=>'Other']);
        $url = route('admin.public-payments.show', $payment);
        $this->get($url)->assertOk()->assertSee('Dashboard notices')->assertSee('This payment notice')
            ->assertSee(route('admin.notices.dismiss', $notice), false)->assertDontSee('Unrelated notice');
        $this->from($url)->post(route('admin.notices.dismiss', $notice))->assertRedirect($url);
        $this->assertNotNull($notice->fresh()->dismissed_at);
        $this->assertSame($admin->id, $notice->fresh()->dismissed_by_user_id);
        $this->assertNull($unrelated->fresh()->dismissed_at);
        $this->get($url)->assertOk()->assertSee('No active dashboard notices for this payment.')
            ->assertDontSee('Dismiss notice');
        $this->assertSame('received', $payment->fresh()->status);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_partial_applications_split_across_plans_without_duplicate_fees_or_charges(): void
    {
        [$p, $admin, $plan, $client, $invoice] = $this->setupPayment();
        [, $second, $secondInvoice] = $this->activePlanWithInvoice();
        $second->memberships()->update(['client_id'=>$client->id]);
        $balances = app(FinancialBalanceService::class);
        $before = [$balances->invoiceBalance($invoice), $balances->invoiceBalance($secondInvoice)];
        $firstKey = (string) Str::uuid();
        $this->applyPayment($p, $plan, $client, ['amount'=>'60.00', 'request_key'=>$firstKey])->assertSessionHasNoErrors();
        $this->applyPayment($p, $plan, $client, ['amount'=>'60.00', 'request_key'=>$firstKey])->assertSessionHasNoErrors();
        $this->assertSame(4000, $p->remainingAmount());
        $this->get(route('admin.public-payments.show', $p))->assertOk()->assertSee('Apply remaining funds')->assertSee('$40.00');
        $this->applyPayment($p, $second, $client, ['amount'=>'40.01', 'request_key'=>(string) Str::uuid()])->assertSessionHasErrors('amount');
        $this->applyPayment($p, $second, $client, ['amount'=>'40.00', 'request_key'=>(string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame(0, $p->remainingAmount());
        $this->assertSame(2, $p->applications()->count());
        $this->assertSame(320, (int) $p->applications()->sum('processing_fee_amount'));
        $this->assertSame([$before[0]-6000, $before[1]-4000], [$balances->invoiceBalance($invoice), $balances->invoiceBalance($secondInvoice)]);
        foreach ($p->applications as $application) {
            $this->assertSame($p->id, $application->payment->publicPayment->id);
            $this->get(route('admin.payments.show', $application->payment))->assertOk()->assertSee('View public payment / refund');
            $this->post(route('admin.payments.reverse', $application->payment), ['reason'=>'Bypass'])->assertSessionHasErrors('payment');
        }
        Mail::assertNothingSent();
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_cancel_allocation_retains_fee_and_can_reapply_without_charging_then_refund_all(): void
    {
        [$p, $admin, $plan, $client, $invoice] = $this->setupPayment();
        [, $second, $secondInvoice] = $this->activePlanWithInvoice();
        $second->memberships()->update(['client_id'=>$client->id]);
        $balances = app(FinancialBalanceService::class);
        $before = [$balances->invoiceBalance($invoice), $balances->invoiceBalance($secondInvoice)];
        $key = (string) Str::uuid();
        $this->applyPayment($p, $plan, $client, ['amount'=>'60.00', 'request_key'=>$key])->assertSessionHasNoErrors();
        $this->applyPayment($p, $second, $client, ['amount'=>'40.00', 'request_key'=>(string) Str::uuid()])->assertSessionHasNoErrors();
        $application = $p->applications()->oldest('id')->firstOrFail();
        $cancelUrl = route('admin.public-payments.applications.cancel', [$p, $application]);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        $this->post($cancelUrl, ['reason'=>'Wrong plan', 'confirm'=>1])->assertSessionHasNoErrors();
        $this->post($cancelUrl, ['reason'=>'Repeated click', 'confirm'=>1])->assertSessionHasNoErrors();
        $this->assertSame(6000, $p->remainingAmount());
        $this->assertSame('Wrong plan', $application->fresh()->cancellation_reason);
        $this->assertSame(320, (int) $p->applications()->whereNull('canceled_at')->sum('processing_fee_amount'));
        $this->assertSame([$before[0], $before[1]-4000], [$balances->invoiceBalance($invoice), $balances->invoiceBalance($secondInvoice)]);
        $this->applyPayment($p, $plan, $client, ['amount'=>'60.00', 'request_key'=>$key])->assertSessionHasNoErrors();
        $this->assertSame(6000, $p->remainingAmount()); // A replay cannot resurrect a canceled allocation.
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Http::fake(fn () => Http::response(['payment'=>$this->provider($p)]));
        $this->applyPayment($p, $second, $client, ['amount'=>'60.00', 'request_key'=>(string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame(0, $p->remainingAmount());
        $this->assertSame(320, (int) $p->applications()->whereNull('canceled_at')->sum('processing_fee_amount'));
        $this->get(route('admin.public-payments.show', $p))->assertOk()->assertSee('Wrong plan')->assertSee('Original processing fee retained');
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn ($r) => Http::response($r->method() === 'GET' ? ['payment'=>$this->provider($p)] : ['refund'=>$this->refund($p, 'COMPLETED')]));
        app(PublicPaymentActionService::class)->execute($p->fresh(), 'refund', $admin, 'Full refund');
        $this->assertSame('refunded', $p->fresh()->status);
        $this->assertNotNull($p->fresh()->plan_reversed_at);
        $this->assertSame(0, $p->applications()->whereNull('canceled_at')->count());
        $this->assertSame($before, [$balances->invoiceBalance($invoice), $balances->invoiceBalance($secondInvoice)]);
        foreach ($p->applications as $row) $this->assertSame(1, $row->payment->financialTransaction->reversedBy()->count());
        app(PublicPaymentAllocationService::class)->reverseRefund($p->fresh());
        $this->assertSame($before, [$balances->invoiceBalance($invoice), $balances->invoiceBalance($secondInvoice)]);
    }

    public function test_cancel_requires_admin_confirmation_reason_and_ownership_and_blocks_used_credit(): void
    {
        [$p, $admin, $plan, $client] = $this->setupPayment();
        $p->update(['base_amount'=>100000, 'amount'=>100320]);
        $this->applyPayment($p, $plan, $client, ['overpayment_disposition'=>'next_invoice_credit'])->assertSessionHasNoErrors();
        $application = $p->applications()->firstOrFail();
        $url = route('admin.public-payments.applications.cancel', [$p, $application]);
        $this->post($url, ['confirm'=>1])->assertSessionHasErrors('reason');
        $this->post($url, ['reason'=>'Wrong plan'])->assertSessionHasErrors('confirm');
        auth()->logout();
        $this->post($url, ['reason'=>'Wrong plan', 'confirm'=>1])->assertRedirect('/admin/login');
        $this->actingAs($admin);
        $other = $p->replicate(['uuid','payment_id']);
        $other->uuid = (string) Str::uuid(); $other->provider_payment_id = 'other-payment'; $other->save();
        $this->post(route('admin.public-payments.applications.cancel', [$other, $application]), ['reason'=>'Wrong plan','confirm'=>1])->assertNotFound();
        app(MonthlyInvoiceService::class)->issue($plan, $plan->billingTerms()->firstOrFail(), $admin, 'INV-CREDIT-'.uniqid(), '2026-09-01', '2026-09-30', '2026-09-03');
        $this->post($url, ['reason'=>'Wrong plan', 'confirm'=>1])->assertSessionHasErrors('payment');
        $this->assertNull($application->fresh()->canceled_at);
        $this->assertSame(0, $p->remainingAmount());
    }

    public function test_legacy_backfill_preserves_ledger_and_links(): void
    {
        [$p, $admin, $plan, $client] = $this->setupPayment();
        $posted = app(PaymentService::class)->post($plan, $admin, $p->amount, 'regular', \App\Enums\PaymentMethod::Card,
            $p->received_at->toDateString(), $client->id, 'square:'.$p->provider_payment_id,
            \App\Enums\OverpaymentDisposition::Principal, 'legacy-test', processingFeeAmount: $p->processing_fee_amount);
        $p->update(['payment_id'=>$posted->id, 'applied_by_user_id'=>$admin->id, 'applied_at'=>now()]);
        $balance = app(FinancialBalanceService::class)->contractBalance($plan);
        $migration = require database_path('migrations/2026_12_29_120000_create_public_payment_applications.php');
        $migration->backfill();
        $this->assertSame(0, $p->remainingAmount());
        $this->assertSame($p->id, $posted->fresh()->publicPayment->id);
        $this->assertSame(320, $p->applications()->sole()->processing_fee_amount);
        $this->assertSame($balance, app(FinancialBalanceService::class)->contractBalance($plan));
        $this->assertDatabaseCount('payments', 1);
    }

    private function activePlanWithInvoice(): array
    {
        $user = User::factory()->create();
        $plan = PaymentPlan::query()->create([
            'plan_number' => 'LP-'.uniqid(), 'title' => 'Test parcel', 'original_purchase_balance' => 1,
            'customary_monthly_payment' => 50_000, 'monthly_due_day' => 3, 'first_due_date' => '2026-08-08',
            'plan_start_date' => '2026-07-26', 'status' => 'draft', 'created_by_user_id' => $user->id, 'updated_by_user_id' => $user->id,
        ]);
        app(ContractOpeningService::class)->open($plan, $user, 2_000_000, 50_000, 0, '2026-07-26');
        $plan->update(['status' => 'active', 'activated_at' => now()]);
        $client = Client::query()->create([
            'client_type' => 'individual', 'first_name' => 'Receipt', 'last_name' => 'Recipient', 'email' => 'payer@example.com',
            'country_code' => 'US', 'created_by_user_id' => $user->id, 'updated_by_user_id' => $user->id,
        ]);
        app(PaymentPlanMembershipService::class)->add($plan, $client, $user, 'primary', '2026-07-26', contactRiskAcknowledgmentMethod: 'admin_contract_acceptance');
        $terms = PaymentPlanBillingTerm::query()->create([
            'payment_plan_id' => $plan->id, 'frequency' => 'monthly', 'invoice_day' => 3, 'due_days_after_issue' => 5,
            'grace_days' => 0, 'scheduled_payment_amount' => 50_000, 'monthly_service_fee' => 2_500,
            'stage_one_enabled' => true, 'stage_one_fee_type' => 'fixed', 'stage_one_fixed_amount' => 2_500,
            'stage_one_minimum_amount' => 0, 'stage_one_days_late' => 1, 'stage_two_enabled' => false,
            'default_eligibility_days' => 60, 'effective_from' => '2026-07-26', 'created_by_user_id' => $user->id,
        ]);
        $invoice = app(MonthlyInvoiceService::class)->issue($plan, $terms, $user, 'INV-'.uniqid(), '2026-08-01', '2026-08-31', '2026-08-03');

        return [$user, $plan->fresh(), $invoice];
    }
}
