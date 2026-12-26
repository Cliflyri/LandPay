<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use App\Services\TithingService;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TithingController extends Controller
{
    public function index(TithingService $service)
    {
        $summary = $service->summary();
        return view('admin.tithing.index',[
            'summary'=>$summary,
            'entries'=>$summary['started'] ? DB::table('tithe_entries')->where('historical',false)->where('income','>',0)
                ->orderByRaw('remaining > 0 desc')->orderByDesc('income_date')->orderByDesc('id')->paginate(30,['*'],'ledger_page')->withQueryString() : null,
            'records'=>$summary['started'] ? DB::table('tithe_records')->orderByDesc('id')->paginate(15,['*'],'records_page')->withQueryString() : null,
        ]);
    }
    public function start(TithingService $service)
    {
        $service->start();
        return to_route('admin.tithing.index')->with('success','Tithe tracking started. The historical estimate has been saved.');
    }
    public function store(Request $request,TithingService $service)
    {
        $data=$request->validate(['amount'=>['required','decimal:0,2','gt:0','max:999999999.99'],'submission_key'=>['required','uuid'],'note'=>['nullable','string','max:1000']]);
        $service->record(Money::toCents($data['amount']),$data['submission_key'],$request->user()->id,$data['note'] ?? null);
        return to_route('admin.tithing.index')->with('success','Tithe recorded.');
    }
    public function review(Request $request,int $entry,TithingService $service)
    {
        $service->review($entry,$request->user()->id);
        return to_route('admin.tithing.index')->with('success','Reversal reviewed. Unrecorded accrual removed; prior tithe recordings preserved.');
    }
}
