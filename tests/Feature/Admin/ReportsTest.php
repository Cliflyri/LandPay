<?php
namespace Tests\Feature\Admin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class ReportsTest extends TestCase{
 use RefreshDatabase;
 public function test_reports_and_exports_are_available_to_admin():void{
  $this->actingAs(User::factory()->create());
  foreach(['payments','receivables','contracts','fees','client-portals'] as $report){
   $response=$this->get(route('admin.reports.show',['report'=>$report]))->assertOk()->assertSee('Print report');
   $name=match($report){'client-portals'=>'Client-Portals','client-sms'=>'Client-SMS',default=>str($report)->title()};
   $response->assertSee('Reports_Landpay_'.$name.'-'.now()->format('Y-m-d'));
   if ($report !== 'client-portals') $response->assertSee('Export CSV');
   if ($report !== 'client-portals') $this->get(route('admin.reports.export',['report'=>$report]))->assertOk()->assertHeader('content-type','text/csv; charset=UTF-8');
  }
 }
 public function test_reports_require_authentication():void{
  $this->get(route('admin.reports.show'))->assertRedirect(route('admin.login'));
 }

 public function test_processing_fee_toggle_changes_rows_totals_and_csv():void{
  $user=User::factory()->create();$this->actingAs($user);
  $plan=\App\Models\PaymentPlan::create(['plan_number'=>'FEE-TOGGLE','title'=>'Fee test',
   'original_purchase_balance'=>100000,'customary_monthly_payment'=>10000,'monthly_due_day'=>1,
   'plan_start_date'=>today(),'status'=>'active','created_by_user_id'=>$user->id,'updated_by_user_id'=>$user->id]);
  $transaction=\App\Models\FinancialTransaction::create(['payment_plan_id'=>$plan->id,'type'=>'payment',
   'gross_amount'=>10320,'effective_date'=>today(),'posted_at'=>now(),'actor_type'=>'administrator','posted_by_user_id'=>$user->id]);
  $payment=\App\Models\Payment::create(['financial_transaction_id'=>$transaction->id,'received_date'=>today(),
   'payment_method'=>'card','gross_amount'=>10320,'current_invoice_amount'=>10000]);
  $payment->allocations()->create(['allocation_type'=>'processing_fee','amount'=>320]);
  $invoice=\App\Models\Invoice::create(['payment_plan_id'=>$plan->id,'invoice_number'=>'INVOICE-FEES',
   'issue_date'=>today(),'due_date'=>today(),'status'=>'paid','created_by_user_id'=>$user->id]);
  foreach([['administrative_fee','Processing Fee',464],['other','2026 Property Tax',1322],
   ['property_tax','Tax collection',1500],['administrative_fee','Document handling',100]] as [$type,$description,$amount]){
   $item=$invoice->items()->create(['source_transaction_id'=>$transaction->id,'item_type'=>$type,
    'description'=>$description,'standard_amount'=>$amount,'amount'=>$amount]);
   $payment->allocations()->create(['allocation_type'=>'service_fee','invoice_id'=>$invoice->id,
    'invoice_item_id'=>$item->id,'amount'=>$amount]);
  }
  foreach([false,true,false] as $include){
   $params=['report'=>'fees','include_processing_fees'=>$include ? '1' : '0'];
   $page=$this->get(route('admin.reports.show',$params))->assertOk();
   $this->assertSame($include ? 3 : 1,$page->viewData('rows')->total());
   $this->assertSame($include ? 884 : 100,$page->viewData('totals')['Assessed']);
   $this->assertSame($include ? 884 : 100,$page->viewData('totals')['Collected']);
   $csv=$this->get(route('admin.reports.export',$params))->assertOk()->streamedContent();
   $this->assertSame($include,str_contains($csv,'Processing Fee'));
   $this->assertStringNotContainsString('2026 Property Tax',$csv);
   $this->assertStringNotContainsString('Tax collection',$csv);
   $this->assertStringContainsString('Document handling',$csv);
  }
 }
}