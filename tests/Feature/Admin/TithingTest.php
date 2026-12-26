<?php
namespace Tests\Feature\Admin;

use App\Models\{User,PaymentPlan,FinancialTransaction,Payment,PaymentAllocation,Invoice,InvoiceItem,TransactionEffect};
use App\Services\TithingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TithingTest extends TestCase
{
    use RefreshDatabase;
    private User $admin;
    private PaymentPlan $plan;
    protected function setUp(): void {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->admin=User::factory()->create();
        $this->plan=PaymentPlan::create([
            'plan_number'=>'LP-TITHE','title'=>'Tithing test','original_purchase_balance'=>1000000,
            'customary_monthly_payment'=>10000,'monthly_due_day'=>1,'first_due_date'=>'2026-12-01',
            'plan_start_date'=>'2026-12-01','status'=>'draft',
            'created_by_user_id'=>$this->admin->id,'updated_by_user_id'=>$this->admin->id,
        ]);
    }
    protected function tearDown(): void { Carbon::setTestNow();parent::tearDown(); }
    private function transaction(string $type='payment',array $extra=[]): FinancialTransaction {
        return FinancialTransaction::create(array_merge([
            'payment_plan_id'=>$this->plan->id,'type'=>$type,'gross_amount'=>10000,
            'effective_date'=>now()->toDateString(),'posted_at'=>now(),'actor_type'=>'administrator',
            'posted_by_user_id'=>$this->admin->id,'description'=>'Test income',
        ],$extra));
    }
    private function payment(int $amount=10000,string $allocation='purchase_balance',?InvoiceItem $item=null,?string $date=null): Payment {
        $tx=$this->transaction();
        $payment=Payment::create(['financial_transaction_id'=>$tx->id,'received_date'=>$date ?? now()->toDateString(),
            'payment_method'=>'cash','gross_amount'=>$amount,'current_invoice_amount'=>0]);
        PaymentAllocation::create(['payment_id'=>$payment->id,'allocation_type'=>$allocation,'amount'=>$amount,
            'invoice_item_id'=>$item?->id,'invoice_id'=>$item?->invoice_id]);
        return $payment;
    }
    private function item(string $type,string $description,?string $key=null): InvoiceItem {
        $invoice=Invoice::create(['payment_plan_id'=>$this->plan->id,'invoice_number'=>'INV-'.Str::random(10),
            'issue_date'=>now()->toDateString(),'due_date'=>now()->toDateString(),'created_by_user_id'=>$this->admin->id]);
        $tx=$this->transaction('invoice_charge',['idempotency_key'=>$key]);
        return InvoiceItem::create(['invoice_id'=>$invoice->id,'source_transaction_id'=>$tx->id,'item_type'=>$type,
            'description'=>$description,'standard_amount'=>10000,'amount'=>10000]);
    }
    public function test_start_snapshots_history_once_and_backdated_new_income_accrues(): void {
        $this->payment(20000);
        $service=app(TithingService::class);
        $service->start();
        $this->assertSame(0,$service->summary()['balance']);
        $this->assertEquals(2000,$service->summary()['state']->historical_estimate);
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->payment(10000,date:'2026-11-15');
        $service->start();
        $this->assertSame(1000,$service->summary()['balance']);
        $this->assertSame(1000,$service->summary()['total']);
        $this->assertEquals(2000,$service->summary()['state']->historical_estimate);
    }
    public function test_partial_exact_excess_and_duplicate_recording(): void {
        $service=app(TithingService::class);$service->start();$this->payment();
        $key=(string)Str::uuid();
        $service->record(400,$key,$this->admin->id,'Partial');
        $service->record(400,$key,$this->admin->id,'Duplicate');
        $this->assertSame(600,$service->summary()['balance']);
        $this->assertDatabaseCount('tithe_records',1);
        $service->record(600,(string)Str::uuid(),$this->admin->id,null);
        $this->assertSame(0,$service->summary()['balance']);
        $this->payment();
        $service->record(1500,(string)Str::uuid(),$this->admin->id,null);
        $this->assertDatabaseHas('tithe_records',['amount'=>1500,'balance_before'=>1000,'balance_after'=>0]);
        $this->payment(2000);
        $this->assertSame(200,$service->summary()['balance']);
        $this->assertEquals(2000,DB::table('tithe_record_entries')->sum('amount'));
    }
    public function test_all_income_categories_and_fee_tax_exclusions(): void {
        $service=app(TithingService::class);$service->start();
        foreach (['scheduled_purchase_payment','monthly_service_fee','documentation_fee','late_fee_stage_1','late_fee_stage_2','administrative_fee','other'] as $type)
            $this->payment(10000,'invoice_item',$this->item($type,'Eligible charge'));
        $this->payment(10000,'service_fee');
        $this->payment(10000,'purchase_balance');
        $this->payment(10000,'processing_fee');
        $this->payment(10000,'client_credit');
        foreach ([
            ['property_tax','Tax',null],['other','2026 Property Taxes',null],
            ['administrative_fee','Processing Fee',null],
            ['administrative_fee','Card surcharge','square-processing-fee:test'],
        ] as [$type,$description,$key]) $this->payment(10000,'invoice_item',$this->item($type,$description,$key));
        $this->assertSame(9000,$service->summary()['balance']);
        $this->assertSame(9000,$service->summary()['balance']);
    }
    public function test_credit_only_accrues_when_applied_to_eligible_items_without_principal_double_count(): void {
        $service=app(TithingService::class);$service->start();$this->payment(20000,'client_credit');
        $this->assertSame(0,$service->summary()['balance']);
        $eligible=$this->item('scheduled_purchase_payment','Plan Payment');
        $tax=$this->item('property_tax','Property Tax');
        $tx=$this->transaction('credit_application');
        foreach ([$eligible,$tax] as $item) TransactionEffect::create([
            'financial_transaction_id'=>$tx->id,'effect_type'=>'invoice_due','amount_delta'=>-10000,
            'component'=>$item->item_type->value,'invoice_id'=>$item->invoice_id,'invoice_item_id'=>$item->id]);
        TransactionEffect::create(['financial_transaction_id'=>$tx->id,'effect_type'=>'purchase_balance',
            'amount_delta'=>-10000,'component'=>'purchase_price_principal']);
        $this->assertSame(1000,$service->summary()['balance']);
    }
    public function test_reminder_uses_first_income_and_restarts_after_partial_recording(): void {
        $service=app(TithingService::class);$service->start();
        Carbon::setTestNow('2026-12-10 10:00:00');$this->payment();
        Carbon::setTestNow('2026-12-17 09:59:59');$this->assertFalse((bool)$service->summary()['due']);
        Carbon::setTestNow('2026-12-17 10:00:00');$this->assertTrue((bool)$service->summary()['due']);
        $service->record(400,(string)Str::uuid(),$this->admin->id,null);
        $this->assertFalse((bool)$service->summary()['due']);
        Carbon::setTestNow('2026-12-24 10:00:00');$this->assertTrue((bool)$service->summary()['due']);
        $service->record(1000,(string)Str::uuid(),$this->admin->id,null);
        Carbon::setTestNow('2027-01-10 10:00:00');$this->payment();
        $this->assertFalse((bool)$service->summary()['due']);
    }
    public function test_reversal_requires_review_and_preserves_recording_history(): void {
        $service=app(TithingService::class);$service->start();$payment=$this->payment();
        $service->record(400,(string)Str::uuid(),$this->admin->id,null);
        $this->transaction('reversal',['reversal_of_transaction_id'=>$payment->financial_transaction_id]);
        $this->assertSame(1,$service->summary()['pending']);
        $this->assertSame(600,$service->summary()['balance']);
        $this->actingAs($this->admin)->post(route('admin.tithing.store'),[
            'amount'=>'1.00','submission_key'=>(string)Str::uuid(),
        ])->assertSessionHasErrors('amount');
        $entry=DB::table('tithe_entries')->where('financial_transaction_id',$payment->financial_transaction_id)->first();
        $service->review($entry->id,$this->admin->id);
        $this->assertSame(0,$service->summary()['balance']);
        $this->assertSame(0,$service->summary()['pending']);
        $this->assertDatabaseHas('tithe_records',['amount'=>400,'balance_after'=>600]);
    }
    public function test_admin_pages_validation_pagination_and_guest_protection(): void {
        $this->get(route('admin.tithing.index'))->assertRedirect();
        $this->post(route('admin.tithing.start'))->assertRedirect();
        $this->actingAs($this->admin)->get(route('admin.tithing.index'))->assertOk()->assertSee('Start tracking');
        $this->post(route('admin.tithing.start'))->assertRedirect();
        for($i=0;$i<31;$i++) $this->payment();
        $this->get(route('admin.tithing.index'))->assertOk()->assertSee('Record Tithe')->assertSee('ledger_page=2',false);
        $this->get(route('admin.actions.index'))->assertOk()->assertSee('Open Tithing Ledger');
        Carbon::setTestNow('2026-12-08 10:00:00');
        $this->get(route('admin.dashboard'))->assertOk()->assertSee('Tithes ready for review');
        $this->post(route('admin.tithing.store'),['amount'=>'0','submission_key'=>(string)Str::uuid()])->assertSessionHasErrors('amount');
        $this->post(route('admin.tithing.store'),['amount'=>'400.00','submission_key'=>(string)Str::uuid(),'note'=>'Recorded'])->assertSessionHasNoErrors()->assertRedirect(route('admin.tithing.index'));
        $this->get(route('admin.dashboard'))->assertOk()->assertDontSee('Tithes ready for review');
        $this->get(route('admin.tithing.index'))->assertOk()->assertSee('$400.00')->assertSee('Recorded');
    }
}
