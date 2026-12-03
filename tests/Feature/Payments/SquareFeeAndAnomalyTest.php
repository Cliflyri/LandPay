<?php

namespace Tests\Feature\Payments;

use App\Enums\OverpaymentDisposition;
use App\Enums\PaymentAllocationType;
use App\Enums\PaymentMethod;
use App\Models\AdminNotice;
use App\Models\AppSetting;
use App\Models\Client;
use App\Models\ClientPaymentIntent;
use App\Models\PaymentPlan;
use App\Models\PaymentPlanClient;
use App\Models\PortalAccount;
use App\Models\User;
use App\Services\ContractOpeningService;
use App\Services\FinancialBalanceService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SquareFeeAndAnomalyTest extends TestCase
{
    use RefreshDatabase;

    public function test_uninvoiced_processing_fee_is_a_non_principal_payment_allocation_and_reverses_with_payment(): void
    {
        [$admin, $client, $plan] = $this->records();
        $payment = app(PaymentService::class)->post(
            $plan,
            $admin,
            10_320,
            'regular',
            PaymentMethod::Card,
            '2026-08-30',
            $client->id,
            'square:payment-1',
            OverpaymentDisposition::Principal,
            'provider:square:payment-1',
            processingFeeAmount: 320,
        );

        $allocations = $payment->allocations()->orderBy('display_order')->get();
        $this->assertSame([PaymentAllocationType::PurchaseBalance, PaymentAllocationType::ProcessingFee], $allocations->pluck('allocation_type')->all());
        $this->assertSame([10_000, 320], $allocations->pluck('amount')->all());
        $this->assertSame(10_320, $payment->gross_amount);
        $this->assertSame(90_000, app(FinancialBalanceService::class)->contractBalance($plan));

        $this->assertSame(0, app(FinancialBalanceService::class)->clientCredit($plan));
        app(PaymentService::class)->reverse($payment, $admin, 'Square refund reconciled manually.');
        $this->assertSame(100_000, app(FinancialBalanceService::class)->contractBalance($plan));
    }

    public function test_square_checkout_posts_extra_payment_with_fee_when_no_invoice_is_open(): void
    {
        [$admin, $client, $plan, $account] = $this->records(withAccount: true);
        AppSetting::putMany(['square_environment' => 'sandbox', 'square_public_id' => 'LOCATION']);
        AppSetting::putEncrypted('square_api_secret', 'square-secret');
        Http::fake(['connect.squareupsandbox.com/v2/payments' => Http::response(['payment' => ['id' => 'square-payment-1', 'status' => 'COMPLETED', 'card_details' => ['card' => ['card_type' => 'CREDIT']]]], 200)]);
        $intent = ClientPaymentIntent::create([
            'payment_plan_id' => $plan->id,
            'client_id' => $client->id,
            'portal_account_id' => $account->id,
            'method' => 'card',
            'amount' => 10_320,
            'base_amount' => 10_000,
            'processing_fee_amount' => 320,
            'card_type' => 'CREDIT',
            'payment_type' => 'regular',
            'overpayment_disposition' => 'principal',
            'status' => 'announced',
            'provider' => 'square',
        ]);

        $result = app(\App\Services\SquareCardPaymentService::class)->pay($intent, 'token');
        $this->assertSame('received', $result->status);
        $this->assertSame([10_000, 320], $result->payment->allocations()->orderBy('display_order')->pluck('amount')->all());
        $this->assertSame(90_000, app(FinancialBalanceService::class)->contractBalance($plan));
        $this->assertSame(0, app(FinancialBalanceService::class)->clientCredit($plan));
        Http::assertSent(fn ($request) => $request['amount_money']['amount'] === 10_320);
    }

    public function test_square_refund_and_dispute_events_create_deduplicated_review_notices(): void
    {
        [$admin, $client, $plan, $account] = $this->records(withAccount: true);
        AppSetting::putEncrypted('square_webhook_secret', 'square-secret');
        $intent = ClientPaymentIntent::create([
            'payment_plan_id' => $plan->id,
            'client_id' => $client->id,
            'portal_account_id' => $account->id,
            'method' => 'card',
            'amount' => 10_320,
            'base_amount' => 10_000,
            'processing_fee_amount' => 320,
            'payment_type' => 'regular',
            'status' => 'received',
            'provider' => 'square',
            'provider_payment_id' => 'square-payment-1',
        ]);

        $refund = ['event_id' => 'refund-event-1', 'type' => 'refund.updated', 'data' => ['object' => ['refund' => ['payment_id' => 'square-payment-1', 'status' => 'COMPLETED', 'amount_money' => ['amount' => 10_320, 'currency' => 'USD']]]]];
        $this->squareWebhook($refund)->assertOk();
        $this->squareWebhook($refund)->assertOk();

        $dispute = ['event_id' => 'dispute-event-1', 'type' => 'dispute.created', 'data' => ['object' => ['dispute' => ['disputed_payment' => ['payment_id' => 'square-payment-1'], 'state' => 'EVIDENCE_REQUIRED', 'amount_money' => ['amount' => 10_320, 'currency' => 'USD']]]]];
        $this->squareWebhook($dispute)->assertOk();

        $this->assertSame(2, AdminNotice::query()->where('client_payment_intent_id', $intent->id)->count());
        $this->assertDatabaseHas('admin_notices', ['provider_event_id' => 'square:refund-event-1', 'title' => 'Square refund requires review']);
        $this->assertDatabaseHas('admin_notices', ['provider_event_id' => 'square:dispute-event-1', 'title' => 'Square payment dispute requires review']);
    }

    public static function feePriorityCases(): array
    {
        return [
            'plan partial' => [false, 100],
            'invoice partial' => [true, 100],
            'plan above monthly fee' => [false, 2000],
            'invoice full' => [true, 13550],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('feePriorityCases')]
    public function test_checkout_pays_its_own_fee_before_existing_allocations(bool $selectedInvoice, int $base): void
    {
        [$admin, $client, $plan] = $this->records();
        $invoice = app(\App\Services\FirstPaymentInvoiceService::class)->issue($plan, $admin, 12000, today(), today()->addDays(5));
        $principal = $invoice->items->first();
        app(\App\Services\InvoiceEditService::class)->update($invoice, $admin, today()->toDateString(), today()->addDays(5)->toDateString(), [
            ['id' => $principal->id, 'type' => 'scheduled_purchase_payment', 'description' => $principal->description, 'amount' => 12000],
            ['type' => 'monthly_service_fee', 'description' => 'Monthly service fee', 'amount' => 1500],
            ['type' => 'administrative_fee', 'description' => 'Processing Fee', 'amount' => 50],
        ]);
        // The remaining allocations must match the pre-fee allocation exactly,
        // including the normal priority of an older processing fee.
        $expected = app(PaymentService::class)->preview($plan, $base, 'regular', invoiceId: $selectedInvoice ? $invoice->id : null)['allocations'];
        AppSetting::putMany(['square_environment' => 'sandbox', 'square_public_id' => 'LOCATION']);
        AppSetting::putEncrypted('square_api_secret', 'square-secret');
        Http::fake(['connect.squareupsandbox.com/v2/payments' => Http::response(['payment' => ['id' => 'priority-payment', 'status' => 'COMPLETED']], 200)]);
        $intent = ClientPaymentIntent::create([
            'payment_plan_id' => $plan->id, 'invoice_id' => $selectedInvoice ? $invoice->id : null,
            'client_id' => $client->id, 'method' => 'card', 'amount' => $base + 33,
            'base_amount' => $base, 'processing_fee_amount' => 33, 'payment_type' => 'regular',
            'status' => 'announced', 'provider' => 'square',
        ]);
        $result = app(\App\Services\SquareCardPaymentService::class)->pay($intent, 'token', $admin);
        $this->assertSame('received', $result->status);
        $allocations = $result->payment->allocations()->orderBy('display_order')->get();
        $fee = $invoice->items()->where('amount', 33)->firstOrFail();
        $this->assertSame($fee->id, $allocations->first()->invoice_item_id);
        $this->assertSame(33, $allocations->first()->amount);
        $this->assertSame(array_column($expected, 'invoice_item_id'), $allocations->slice(1)->pluck('invoice_item_id')->all());
        $this->assertSame(array_column($expected, 'amount'), $allocations->slice(1)->pluck('amount')->all());
        $this->assertSame($base + 33, $result->payment->gross_amount);
        $this->assertSame($base + 33, $result->payment->current_invoice_amount);
        $this->assertSame(13550 - $base, app(FinancialBalanceService::class)->invoiceBalance($invoice));
        $this->assertSame($base === 13550 ? 'paid' : 'partially_paid', $invoice->fresh()->status->value);
    }


    public static function uncertainCheckouts(): array
    {
        return ['portal timeout' => [false, true], 'portal server error' => [false, false], 'secure invoice timeout' => [true, true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('uncertainCheckouts')]
    public function test_client_timeout_blocks_retries_and_completed_webhook_recovers_once_with_fee(bool $secure, bool $timeout): void
    {
        [$admin, $client, $plan, $account] = $this->records(withAccount: true);
        $invoice = app(\App\Services\FirstPaymentInvoiceService::class)->issue($plan, $admin, 10000, today(), today()->addDays(5));
        AppSetting::putMany(['card_provider' => 'square', 'payment_card_enabled' => '1', 'square_checkout_experience' => 'landpay', 'square_environment' => 'sandbox', 'square_public_id' => 'LOCATION', 'square_processing_fee_enabled' => '1', 'square_processing_fee_percent' => '2.9', 'square_processing_fee_amount' => '30']);
        AppSetting::putEncrypted('square_api_secret', 'square-secret');
        AppSetting::putEncrypted('square_webhook_secret', 'square-secret');
        Http::preventStrayRequests();
        $attempts = 0;
        Http::fake(function () use (&$attempts, $timeout) {
            $attempts++;
            if ($timeout) throw new \Illuminate\Http\Client\ConnectionException('Response lost after charge');
            return Http::response([], 500);
        });
        $prefix = $secure ? 'secure-invoice.payment.' : 'portal.make-payment.';
        if ($secure) {
            $this->actingAs($admin)->post(route('admin.invoices.secure-link.store', $invoice));
            $this->get(session('secure_link_url'))->assertRedirect();
        }
        $view = $this->actingAs($account, 'client')->get(route($prefix.'create'))->assertOk();
        $data = ['checkout_key' => $view->viewData('checkoutKey'), 'payment_plan_id' => $plan->id, 'invoice_id' => $invoice->id, 'amount' => '100.00', 'method' => 'card', 'square_source_id' => 'token', 'square_card_type' => 'CREDIT'];
        $this->post(route($prefix.'store'), $data)->assertRedirect();
        $intent = ClientPaymentIntent::query()->sole();
        $this->assertSame('review_required', $intent->status);
        $this->assertDatabaseHas('admin_notices', ['client_payment_intent_id' => $intent->id, 'type' => 'provider_payment_exception']);
        $this->get(route($prefix.'show', $intent))->assertOk()->assertSee('please check your card charges before trying again.');
        $this->post(route($prefix.'store'), $data)->assertRedirect(route($prefix.'show', $intent));
        $freshKey = $this->get(route($prefix.'create'))->viewData('checkoutKey');
        $this->post(route($prefix.'store'), array_replace($data, ['checkout_key' => $freshKey]))->assertRedirect(route($prefix.'show', $intent));
        $this->assertSame(1, $attempts);
        $this->assertDatabaseCount('client_payment_intents', 1);
        $this->assertDatabaseCount('payments', 0);

        $payload = ['type' => 'payment.updated', 'data' => ['object' => ['payment' => ['id' => 'recovered-payment', 'reference_id' => $intent->uuid, 'status' => 'COMPLETED', 'amount_money' => ['amount' => 10320, 'currency' => 'USD']]]]];
        $this->squareWebhook($payload)->assertOk();
        $this->squareWebhook($payload)->assertOk();
        $this->assertSame('received', $intent->fresh()->status);
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame(0, app(FinancialBalanceService::class)->invoiceBalance($invoice));
        $this->assertSame(90000, app(FinancialBalanceService::class)->contractBalance($plan));
        $this->assertSame(1, $invoice->items()->where('description', 'Processing Fee')->count());
        $this->assertSame(1, AdminNotice::where('client_payment_intent_id', $intent->id)->where('type', 'online_payment_received')->count());
        // Replaying the original form still succeeds after its invoice is fully paid.
        $this->post(route($prefix.'store'), $data)->assertRedirect(route($prefix.'show', $intent));
        $this->assertSame(1, $attempts);
    }

    public function test_direct_square_webhook_rejects_amount_mismatch_and_retries_posting_failure(): void
    {
        [$admin, $client, $plan] = $this->records();
        AppSetting::putEncrypted('square_webhook_secret', 'square-secret');
        $intent = ClientPaymentIntent::create(['payment_plan_id' => $plan->id, 'client_id' => $client->id, 'method' => 'card', 'amount' => 10000, 'base_amount' => 10000, 'payment_type' => 'regular', 'overpayment_disposition' => 'principal', 'provider' => 'square', 'status' => 'review_required', 'provider_payment_id' => 'recover-posting']);
        $payload = ['type' => 'payment.updated', 'data' => ['object' => ['payment' => ['id' => 'recover-posting', 'reference_id' => $intent->uuid, 'status' => 'COMPLETED', 'amount_money' => ['amount' => 9999, 'currency' => 'USD']]]]];
        $this->squareWebhook($payload)->assertOk();
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame('review_required', $intent->fresh()->status);
        $invalid = $payload;
        unset($invalid['data']['object']['payment']['amount_money']);
        $this->squareWebhook($invalid)->assertOk();
        $invalid['data']['object']['payment']['amount_money'] = ['amount' => 10000, 'currency' => 'EUR'];
        $this->squareWebhook($invalid)->assertOk();
        $this->assertDatabaseCount('payments', 0);
        $payload['data']['object']['payment']['amount_money']['amount'] = 10000;
        $this->squareWebhook($payload)->assertOk();
        $this->squareWebhook($payload)->assertOk();
        $this->assertSame('received', $intent->fresh()->status);
        $this->assertDatabaseCount('payments', 1);
    }


    public function test_webhook_before_checkout_response_posts_once_and_client_key_is_scoped(): void
    {
        [$admin, $client, $plan, $account] = $this->records(withAccount: true);
        AppSetting::putMany(['card_provider' => 'square', 'payment_card_enabled' => '1', 'square_checkout_experience' => 'landpay', 'square_environment' => 'sandbox']);
        AppSetting::putEncrypted('square_api_secret', 'square-secret');
        AppSetting::putEncrypted('square_webhook_secret', 'square-secret');
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            $payment = ['id' => 'webhook-first', 'reference_id' => $request['reference_id'], 'status' => 'COMPLETED', 'amount_money' => $request['amount_money']];
            $this->squareWebhook(['type' => 'payment.updated', 'data' => ['object' => ['payment' => $payment]]])->assertOk();
            return Http::response(['payment' => $payment]);
        });
        $view = $this->actingAs($account, 'client')->get(route('portal.make-payment.create'))->assertOk();
        $data = ['checkout_key' => $view->viewData('checkoutKey'), 'payment_plan_id' => $plan->id, 'amount' => '100.00', 'method' => 'card', 'square_source_id' => 'token', 'square_card_type' => 'DEBIT', 'overpayment_disposition' => 'principal'];
        $this->post(route('portal.make-payment.store'), $data)->assertRedirect();
        $intent = ClientPaymentIntent::query()->sole();
        $this->assertSame('received', $intent->status);
        $this->post(route('portal.make-payment.store'), $data)->assertRedirect(route('portal.make-payment.show', $intent));
        $this->assertDatabaseCount('payments', 1);
        Http::assertSentCount(1);
        // Even a known key belonging to another client cannot be reused.
        $otherClient = $client->replicate(['uuid', 'email']);
        $otherClient->email = 'other@example.com';
        $otherClient->save();
        $intent->update(['client_id' => $otherClient->id]);
        $this->post(route('portal.make-payment.store'), $data)->assertNotFound();
        Http::assertSentCount(1);
    }


    public function test_client_payment_status_messages_match_the_result(): void
    {
        [, $client, $plan, $account] = $this->records(withAccount: true);
        $intent = ClientPaymentIntent::create(['payment_plan_id' => $plan->id, 'client_id' => $client->id, 'portal_account_id' => $account->id, 'method' => 'card', 'amount' => 10000, 'payment_type' => 'regular', 'status' => 'announced']);
        $this->actingAs($account, 'client');
        foreach ([
            ['card', 'received', 'Payment received', "you're all set"],
            ['card', 'review_required', 'Checking your payment', 'please check your card charges before trying again.'],
            ['card', 'checkout_pending', 'Awaiting payment confirmation', 'Please check your card charges before trying again.'],
            ['card', 'announced', 'Awaiting payment confirmation', 'Please check your card charges before trying again.'],
            ['card', 'failed', 'Payment unsuccessful', "Your card payment didn't go through."],
            ['zelle', 'cancelled', 'Payment notification cancelled', "This doesn't cancel any money you already sent."],
            ['zelle', 'announced', 'Administrator notified', "We've been notified of your planned payment."],
        ] as [$method, $status, $heading, $message]) {
            $intent->update(['method' => $method, 'status' => $status]);
            $this->get(route('portal.make-payment.show', $intent))->assertOk()->assertSee($heading)->assertSee($message, false);
        }
    }

    private function squareWebhook(array $payload)
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = base64_encode(hash_hmac('sha256', url('/webhooks/square').$body, 'square-secret', true));

        return $this->call('POST', route('webhooks.provider', 'square'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SQUARE_HMACSHA256_SIGNATURE' => $signature,
        ], $body);
    }

    private function records(bool $withAccount = false): array
    {
        $admin = User::factory()->create(['status' => 'active']);
        $client = Client::create(['client_type' => 'individual', 'first_name' => 'Paying', 'last_name' => 'Client', 'email' => 'payer@example.com', 'country_code' => 'US', 'created_by_user_id' => $admin->id, 'updated_by_user_id' => $admin->id]);
        $plan = PaymentPlan::create(['plan_number' => 'LP-FEE', 'title' => 'Payment plan', 'original_purchase_balance' => 1, 'customary_monthly_payment' => 10_000, 'monthly_due_day' => 1, 'first_due_date' => '2026-08-06', 'plan_start_date' => '2026-08-01', 'status' => 'draft', 'created_by_user_id' => $admin->id, 'updated_by_user_id' => $admin->id]);
        app(ContractOpeningService::class)->open($plan, $admin, 100_000, 0, 0, '2026-08-01');
        $plan->update(['status' => 'active', 'activated_at' => now()]);
        PaymentPlanClient::create(['payment_plan_id' => $plan->id, 'client_id' => $client->id, 'role' => 'primary', 'responsibility' => 'joint', 'receives_invoices' => true, 'effective_from' => '2026-08-01', 'contact_risk_acknowledged_at' => now(), 'contact_risk_acknowledgment_method' => 'admin_contract_acceptance', 'created_by_user_id' => $admin->id]);

        if (! $withAccount) return [$admin, $client, $plan];

        $account = PortalAccount::create(['client_id' => $client->id, 'email' => $client->email, 'password' => 'password', 'enabled' => true]);
        return [$admin, $client, $plan, $account];
    }
}
