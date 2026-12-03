<?php

namespace Tests\Feature\Portal;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceAccessLink;
use App\Models\PaymentPlan;
use App\Models\PaymentPlanBillingTerm;
use App\Models\PortalInvitation;
use App\Models\PortalAccount;
use App\Models\User;
use App\Services\ContractOpeningService;
use App\Services\PaymentPlanMembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SecureInvoiceAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_secure_link_opens_only_the_invoice_and_its_payment_options(): void
    {
        [$admin, $invoice] = $this->invoice();
        $response = $this->actingAs($admin)->post(route('admin.invoices.secure-link.store', $invoice));
        $response->assertSessionHas('secure_link_url');
        $url = session('secure_link_url');
        $this->assertTrue(InvoiceAccessLink::query()->first()->isActive());

        $this->get($url)->assertRedirect(route('secure-invoice.show'))->assertSessionHas('secure_invoice_link_id');
        $this->assertTrue(InvoiceAccessLink::query()->first()->isActive());
        $this->assertNotSame('voided', $invoice->fresh()->status->value);
        $this->get(route('secure-invoice.show'))
            ->assertOk()
            ->assertSee('Secure invoice access')
            ->assertSee($invoice->invoice_number)
            ->assertSee('Pay Now');

        $this->get(route('secure-invoice.payment.create'))
            ->assertOk()
            ->assertSee('Choose a payment method')
            ->assertSee('Secure invoice access')
            ->assertSee(route('secure-invoice.payment.store'), false);

        $this->get(route('portal.dashboard'))->assertRedirect(route('portal.login'));
    }

    public function test_expired_and_revoked_links_require_normal_login(): void
    {
        [$admin, $invoice] = $this->invoice();
        $this->actingAs($admin)->post(route('admin.invoices.secure-link.store', $invoice));
        $url = session('secure_link_url');
        InvoiceAccessLink::query()->where('invoice_id', $invoice->id)->update(['expires_at' => now()->subMinute()]);

        $this->get($url)->assertRedirect(route('portal.login'))->assertSessionHas('status');
        $this->actingAs($admin)->post(route('admin.invoices.secure-link.regenerate', $invoice));
        $newUrl = session('secure_link_url');
        $this->delete(route('admin.invoices.secure-link.destroy', $invoice))->assertSessionHas('success');
        $this->get($newUrl)->assertRedirect(route('portal.login'));
    }

    public function test_client_without_active_portal_can_request_an_invitation_from_secure_invoice(): void
    {
        Mail::fake();
        [$admin, $invoice] = $this->invoice();
        $this->actingAs($admin)->post(route('admin.invoices.secure-link.store', $invoice));
        $this->get(session('secure_link_url'))->assertRedirect(route('secure-invoice.show'));
        $this->get(route('secure-invoice.show'))->assertOk()->assertSee('Activate my client portal');
        $this->post(route('secure-invoice.portal-invitation.store'))->assertRedirect()->assertSessionHas('status');
        $this->assertSame($invoice->created_by_user_id, PortalInvitation::query()->sole()->invited_by_user_id);
    }

    public function test_active_portal_is_not_offered_activation_from_secure_invoice(): void
    {
        Mail::fake();
        [$admin, $invoice] = $this->invoice();
        $client = $invoice->paymentPlan->memberships()->whereNull('effective_to')->firstOrFail()->client;
        PortalAccount::query()->create(['client_id'=>$client->id,'email'=>$client->email,'password'=>'password','enabled'=>true]);
        $this->actingAs($admin)->post(route('admin.invoices.secure-link.store', $invoice));
        $this->get(session('secure_link_url'))->assertRedirect(route('secure-invoice.show'));
        $this->get(route('secure-invoice.show'))->assertOk()->assertDontSee('Activate my client portal');
        $this->post(route('secure-invoice.portal-invitation.store'))->assertRedirect()->assertSessionHas('status');
        $this->assertDatabaseCount('portal_invitations',0);
    }


    public function test_payment_page_exposes_only_linked_invoice_and_rejects_another_selection(): void
    {
        [$admin, $invoice] = $this->invoice();
        $other = app(\App\Services\FirstPaymentInvoiceService::class)->issue($invoice->paymentPlan, $admin, 7777, today(), today()->addDays(5));
        $this->actingAs($admin)->post(route('admin.invoices.secure-link.store', $invoice));
        $this->get(session('secure_link_url'))->assertRedirect();
        $view = $this->get(route('secure-invoice.payment.create', ['invoice' => $other->id]))->assertOk()
            ->assertSee($invoice->invoice_number)->assertDontSee($other->invoice_number);
        $this->assertSame([$invoice->id], $view->viewData('plans')->sole()->invoices->pluck('id')->all());
        $this->assertSame($invoice->id, $view->viewData('input')['invoice_id']);
        $data = ['payment_plan_id' => $invoice->payment_plan_id, 'invoice_id' => $other->id, 'amount' => '1.00', 'method' => 'zelle'];
        $this->postJson(route('secure-invoice.payment.store'), $data)->assertNotFound();
        $this->assertDatabaseCount('client_payment_intents', 0);
        $this->postJson(route('secure-invoice.payment.store'), array_replace($data, ['invoice_id' => $invoice->id]))->assertOk();
        $this->assertDatabaseHas('client_payment_intents', ['invoice_id' => $invoice->id, 'amount' => 100]);
    }

    private function invoice(): array
    {
        $admin = User::factory()->create();
        $client = Client::query()->create([
            'client_type' => 'individual', 'first_name' => 'Mobile', 'last_name' => 'Client',
            'email' => 'mobile@example.com', 'country_code' => 'US',
            'created_by_user_id' => $admin->id, 'updated_by_user_id' => $admin->id,
        ]);
        $plan = PaymentPlan::query()->create([
            'plan_number' => 'LP-SECURE', 'title' => 'Secure invoice plan', 'purchase_price' => 100000,
            'documentation_fee_standard' => 0, 'documentation_fee_waived' => 0,
            'original_purchase_balance' => 1, 'customary_monthly_payment' => 10000, 'monthly_service_fee' => 0,
            'monthly_due_day' => 1, 'first_due_date' => '2026-08-06', 'plan_start_date' => '2026-08-01',
            'status' => 'draft', 'created_by_user_id' => $admin->id, 'updated_by_user_id' => $admin->id,
        ]);
        app(PaymentPlanMembershipService::class)->add($plan, $client, $admin, 'primary', '2026-08-01', contactRiskAcknowledgmentMethod: 'admin_contract_acceptance');
        app(ContractOpeningService::class)->open($plan, $admin, 100000, 0, 0, '2026-08-01');
        $plan->update(['status' => 'active', 'activated_at' => now()]);
        PaymentPlanBillingTerm::query()->create([
            'payment_plan_id' => $plan->id, 'frequency' => 'monthly', 'invoice_day' => 1,
            'due_days_after_issue' => 5, 'grace_days' => 2, 'scheduled_payment_amount' => 10000,
            'monthly_service_fee' => 0, 'stage_one_enabled' => false, 'stage_one_fee_type' => 'fixed',
            'stage_one_fixed_amount' => 0, 'stage_one_minimum_amount' => 0, 'stage_one_days_late' => 3,
            'stage_two_enabled' => false, 'default_eligibility_days' => 60,
            'effective_from' => '2026-08-01', 'created_by_user_id' => $admin->id,
        ]);
        $this->actingAs($admin)->post(route('admin.plans.invoices.store', $plan), [
            'billing_month' => '2026-08', 'monthly_fee_waiver' => '0.00',
        ])->assertRedirect();

        return [$admin, Invoice::query()->sole()];
    }
}
