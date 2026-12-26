<?php
namespace Tests\Feature\Admin;
use App\Models\{User,PaymentPlan,FinancialTransaction,TransactionEffect,Payment,AdminReminder,SaleCompletionDecision};
use App\Services\CompletedSalesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CompletedSalesTest extends TestCase
{
    use RefreshDatabase;
    private User $admin;
    protected function setUp():void { parent::setUp();Carbon::setTestNow('2026-12-26 10:00:00');$this->admin=User::factory()->create(); }
    protected function tearDown():void { Carbon::setTestNow();parent::tearDown(); }
    private function plan(string $number='LP-SALE'):PaymentPlan {
        $p=PaymentPlan::create(['plan_number'=>$number,'title'=>'Sale property','original_purchase_balance'=>10000,
            'purchase_price'=>10000,'documentation_fee_standard'=>0,'documentation_fee_waived'=>0,'customary_monthly_payment'=>1000,'monthly_due_day'=>1,
            'first_due_date'=>'2025-01-01','plan_start_date'=>'2025-01-01','status'=>'active',
            'created_by_user_id'=>$this->admin->id,'updated_by_user_id'=>$this->admin->id]);
        $this->event($p,'opening_purchase_balance',10000,'2025-01-01');
        return $p;
    }
    private function event(PaymentPlan $p,string $type,int $delta,string $date,?int $reversal=null):FinancialTransaction {
        $t=FinancialTransaction::create(['payment_plan_id'=>$p->id,'type'=>$type,'gross_amount'=>abs($delta),
            'effective_date'=>$date,'posted_at'=>$date.' 10:00:00','actor_type'=>'administrator',
            'posted_by_user_id'=>$this->admin->id,'reversal_of_transaction_id'=>$reversal]);
        if($delta!==0) TransactionEffect::create(['financial_transaction_id'=>$t->id,'effect_type'=>'purchase_balance',
            'amount_delta'=>$delta,'component'=>'purchase_price_principal']);
        if($type==='payment') Payment::create(['financial_transaction_id'=>$t->id,'received_date'=>$date,
            'payment_method'=>'cash','gross_amount'=>abs($delta),'current_invoice_amount'=>0]);
        return $t;
    }
    private function row(PaymentPlan $p):array { return app(CompletedSalesService::class)->row($p->fresh()); }
    private function decide(PaymentPlan $p,string $mode,?string $date=null){
        return $this->actingAs($this->admin)->from(route('admin.reports.completed-sales'))
            ->post(route('admin.sale-completion.update',$p),['mode'=>$mode,'completion_date'=>$date,'reason'=>'Outside obligations reviewed']);
    }
    public function test_final_payment_year_is_independent_of_closing_and_later_fee_payments():void {
        $p=$this->plan();$this->event($p,'payment',-9000,'2025-12-01');$this->event($p,'payment',-1000,'2026-02-01');
        $this->event($p,'payment',0,'2027-01-01');
        $r=$this->row($p);
        $this->assertSame('completed',$r['group']);$this->assertSame('2026-02-01',$r['automatic']->toDateString());
        $this->assertSame('2026-02-01',$r['latestPayment']->toDateString());
        $p->update(['status'=>'closed']);$this->assertSame('completed',$this->row($p)['group']);
        $this->actingAs($this->admin)->get(route('admin.reports.completed-sales'))->assertOk()->assertSee('LP-SALE')->assertSee('2026');
        $this->get(route('admin.reports.completed-sales',['year'=>2025]))->assertOk()->assertDontSee('LP-SALE');
    }
    public function test_adjustments_writeoffs_and_imported_credit_need_review_but_adjusted_then_paid_plan_qualifies():void {
        foreach(['adjustment','write_off','opening_principal_credit'] as $i=>$type){
            $p=$this->plan('LP-REVIEW-'.$i);$this->event($p,$type,-10000,'2026-03-01');
            $this->assertSame('review',$this->row($p)['group']);$this->assertNull($this->row($p)['automatic']);
        }
        $p=$this->plan('LP-ADJUSTED');$this->event($p,'adjustment',-1000,'2026-03-01');
        $this->event($p,'payment',-9000,'2026-04-01');$this->assertSame('completed',$this->row($p)['group']);
        $p=$this->plan('LP-CREDIT');$this->event($p,'credit_application',-10000,'2026-04-02');
        $this->assertSame('completed',$this->row($p)['group']);
    }
    public function test_override_defer_exclude_restore_and_audit():void {
        $p=$this->plan();$this->event($p,'payment',-10000,'2026-12-20');
        $this->decide($p,'manual','2027-01-02')->assertSessionHasNoErrors();
        $this->assertSame('2026-12-20',$this->row($p)['automatic']->toDateString());
        $this->assertSame('2027-01-02',$this->row($p)['effective']->toDateString());
        $this->get(route('admin.reports.completed-sales',['year'=>2027]))->assertSee('LP-SALE');
        $this->get(route('admin.reports.completed-sales',['year'=>2026]))->assertDontSee('LP-SALE');
        $this->decide($p,'deferred')->assertSessionHasNoErrors();
        $this->assertNull($this->row($p)['effective']);
        $this->get(route('admin.reports.completed-sales',['year'=>2025]))->assertSee('LP-SALE');
        $this->decide($p,'excluded');$this->assertSame('excluded',$this->row($p)['group']);
        $this->decide($p,'automatic');$this->assertSame('2026-12-20',$this->row($p)['effective']->toDateString());
        $this->assertDatabaseCount('sale_completion_decisions',1);
        $this->assertDatabaseCount('audit_logs',4);
        $this->assertDatabaseHas('audit_logs',['event'=>'sale_completion.updated','actor_user_id'=>$this->admin->id]);
    }
    public function test_payoff_reversal_removes_automatic_sale_and_flags_manual_completion():void {
        $p=$this->plan();$payment=$this->event($p,'payment',-10000,'2026-12-20');
        $this->decide($p,'manual','2026-12-21');
        $this->event($p,'reversal',10000,'2026-12-26',$payment->id);
        $this->assertSame('review',$this->row($p)['group']);
        $this->assertStringContainsString('reopened',$this->row($p)['issue']);
        $this->decide($p,'automatic');$this->assertNotSame('completed',$this->row($p)['group']);
        $this->event($p,'payment',-10000,'2027-01-03');
        $this->assertSame('2027-01-03',$this->row($p)['automatic']->toDateString());
    }
    public function test_export_and_print_include_all_pages_and_separate_pending_sections():void {
        for($i=1;$i<=26;$i++){ $p=$this->plan('LP-'.str_pad($i,3,'0',STR_PAD_LEFT));$this->event($p,'payment',-10000,'2026-02-01'); }
        $deferred=$this->plan('LP-DEFERRED');$this->decide($deferred,'deferred');
        $review=$this->plan('LP-REVIEW');$this->event($review,'write_off',-10000,'2026-03-01');
        $excluded=$this->plan('LP-EXCLUDED');$this->decide($excluded,'excluded');
        $this->get(route('admin.reports.completed-sales'))->assertOk()->assertSee('completed_page=2',false)->assertDontSee('LP-026')->assertSee('LP-DEFERRED')->assertSee('LP-REVIEW');
        $this->get(route('admin.reports.completed-sales',['print'=>1]))->assertOk()->assertSee('LP-026')->assertSee('LP-DEFERRED')->assertSee('LP-REVIEW')->assertDontSee('LP-EXCLUDED');
        $response=$this->get(route('admin.reports.completed-sales.export'))->assertOk();
        $csv=$response->streamedContent();
        $this->assertStringContainsString('LP-026',$csv);$this->assertStringContainsString('deferred,2026',$csv);
        $this->assertStringContainsString('review,2026',$csv);$this->assertStringNotContainsString('LP-EXCLUDED',$csv);
    }
    public function test_routes_validation_plan_modal_and_reminder_destination():void {
        $p=$this->plan();
        $this->get(route('admin.reports.completed-sales'))->assertRedirect();
        $this->post(route('admin.sale-completion.update',$p),[])->assertRedirect();
        $this->actingAs($this->admin)->get(route('admin.reports.show'))->assertOk()->assertSee('Completed Sales by Year');
        $this->get(route('admin.plans.show',$p))->assertOk()->assertSee('Adjust completion date');
        $this->post(route('admin.sale-completion.update',$p),['mode'=>'manual','reason'=>'Test'])->assertSessionHasErrors('completion_date');
        $this->post(route('admin.sale-completion.update',$p),['mode'=>'deferred'])->assertSessionHasErrors('reason');
        $this->get(route('admin.reports.completed-sales',['year'=>'bad']))->assertSessionHasErrors('year');
        $this->get(route('admin.reminders.create'))->assertOk()->assertSee('Completed Sales by Year');
        $this->post(route('admin.reminders.store'),['title'=>'Review completed sales','day_of_month'=>1,'display_time'=>'08:00','destination'=>'completed_sales_report','active'=>1])->assertSessionHasNoErrors();
        $reminder=AdminReminder::where('title','Review completed sales')->firstOrFail();
        $this->assertSame(route('admin.reports.completed-sales'),$reminder->destinationUrl());
    }
    public function test_report_exclusions_and_terminated_plans_are_not_automatic_sales():void {
        $p=$this->plan();$this->event($p,'payment',-10000,'2026-01-01');
        $p->update(['status'=>'terminated']);$this->assertSame('review',$this->row($p)['group']);
        $p->update(['excluded_from_reports'=>true]);$this->assertCount(0,app(CompletedSalesService::class)->rows());
    }
}
