<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use App\Models\{AuditLog,PaymentPlan,SaleCompletionDecision};
use App\Services\CompletedSalesService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CompletedSalesController extends Controller
{
    private function data(Request $request,CompletedSalesService $service): array {
        $request->validate(['year'=>['nullable','integer','between:1900,2199']]);
        $year=(int)($request->input('year') ?: now()->year);
        $rows=$service->rows();
        $earliest=$rows->map(fn($r)=>$r['effective']?->year ?? $r['plan']->plan_start_date?->year)->filter()->min() ?? now()->year;
        $years=collect(range(max(1900,min($earliest,now()->year)),now()->year))
            ->merge($rows->map(fn($r)=>$r['effective']?->year)->filter())->push($year)->unique()->sortDesc()->values();
        $groups=[
            'completed'=>$rows->filter(fn($r)=>$r['group']==='completed' && $r['effective']?->year===$year)->values(),
            'deferred'=>$rows->where('group','deferred')->values(),
            'review'=>$rows->where('group','review')->values(),
            'excluded'=>$rows->where('group','excluded')->values(),
        ];
        return compact('year','years','groups');
    }
    public function index(Request $request,CompletedSalesService $service){
        $data=$this->data($request,$service);
        $data['printing']=$request->boolean('print');
        $data['count']=$data['groups']['completed']->count();
        if(!$data['printing']) foreach($data['groups'] as $key=>$rows){
            $page=max(1,(int)$request->input($key.'_page',1));
            $data['groups'][$key]=(new LengthAwarePaginator($rows->forPage($page,25)->values(),$rows->count(),25,$page,
                ['path'=>$request->url(),'pageName'=>$key.'_page']))->withQueryString();
        }
        return view('admin.reports.completed-sales',$data);
    }
    public function export(Request $request,CompletedSalesService $service){
        $data=$this->data($request,$service);
        return response()->streamDownload(function()use($data){
            $out=fopen('php://output','w');
            fputcsv($out,['Section','Report year','Client','Plan','APN','Property','Plan start date','Final payoff date','Last purchase payment date','Effective sale completion date','Date source','Closing status','Purchase balance','Reason / review note'],',','"','');
            foreach(['completed','deferred','review'] as $group) foreach($data['groups'][$group] as $r){
                $client=$r['client'];$plan=$r['plan'];
                $values=[$group,$data['year'],$client?->organization_name ?: trim(($client?->first_name ?? '').' '.($client?->last_name ?? '')),
                    $plan->plan_number,$plan->apn,$plan->title,$plan->plan_start_date?->toDateString(),
                    $r['automatic']?->toDateString(),$r['latestPayment']?->toDateString(),$r['effective']?->toDateString(),
                    $r['mode'],$plan->closing?->label() ?? ucfirst($plan->status),number_format($r['balance']/100,2,'.',''),
                    trim(($r['decision']?->reason ?? '').' '.($r['issue'] ?? ''))];
                // Keep spreadsheet applications from interpreting user-entered text as formulas.
                $values=array_map(fn($v)=>is_string($v)&&preg_match('/^[\s]*[=+@-]/u',$v) ? "'".$v : $v,$values);
                fputcsv($out,$values,',','"','');
            }
            fclose($out);
        },'landpay-completed-sales-'.$data['year'].'.csv',['Content-Type'=>'text/csv; charset=UTF-8']);
    }
    public function update(Request $request,PaymentPlan $plan){
        $data=$request->validate([
            'mode'=>['required',Rule::in(['automatic','manual','deferred','excluded'])],
            'completion_date'=>['nullable','required_if:mode,manual','date_format:Y-m-d','after_or_equal:1900-01-01','before:2200-01-01'],
            'reason'=>['required','string','max:1000'],
        ]);
        DB::transaction(function()use($plan,$request,$data){
            PaymentPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $decision=SaleCompletionDecision::firstOrNew(['payment_plan_id'=>$plan->id]);
            $before=$decision->exists ? $decision->only(['mode','completion_date','reason','financial_revision']) : null;
            $decision->fill([
                'mode'=>$data['mode'],'completion_date'=>$data['mode']==='manual' ? $data['completion_date'] : null,
                'reason'=>$data['reason'],'updated_by'=>$request->user()->id,
                'financial_revision'=>$plan->financialTransactions()->max('id') ?? 0,
            ])->save();
            AuditLog::create([
                'actor_type'=>'administrator','actor_user_id'=>$request->user()->id,'event'=>'sale_completion.updated',
                'auditable_type'=>PaymentPlan::class,'auditable_id'=>$plan->id,'before_values'=>$before,
                'after_values'=>$decision->only(['mode','completion_date','reason','financial_revision']),
                'ip_address'=>$request->ip(),'user_agent'=>str($request->userAgent())->limit(500),
            ]);
        });
        return back()->with('success','Sale completion reporting updated.');
    }
}
