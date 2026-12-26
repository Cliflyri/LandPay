<?php
namespace App\Services;
use App\Models\PaymentPlan;
use Illuminate\Support\Collection;

class CompletedSalesService
{
    public function relations(): array {
        return ['saleCompletionDecision.administrator','closing','memberships.client','financialTransactions.effects','financialTransactions.payment'];
    }

    public function row(PaymentPlan $plan): array {
        $plan->loadMissing($this->relations());
        $transactions=$plan->financialTransactions;
        $reversed=$transactions->pluck('reversal_of_transaction_id')->filter()->all();
        $balance=0;$automatic=null;$latestPayment=null;
        // Cancel reversed postings rather than letting their old payment dates create a sale.
        $events=$transactions->reject(fn($t)=>$t->reversal_of_transaction_id || in_array($t->id,$reversed,true))
            ->sortBy(fn($t)=>[
                ($t->payment?->received_date ?? ($t->type->value==='credit_application' ? $t->posted_at : $t->effective_date))->format('Y-m-d'),
                $t->id,
            ]);
        foreach($events as $transaction){
            $delta=(int)$transaction->effects->where('effect_type',\App\Enums\FinancialEffectType::PurchaseBalance)->sum('amount_delta');
            $before=$balance;$balance+=$delta;
            if($balance>0){$automatic=null;}
            $isPayment=in_array($transaction->type->value,['payment','credit_application'],true);
            if($transaction->payment && $delta<0) $latestPayment=$transaction->payment->received_date;
            if($before>0 && $balance<=0 && $delta<0){
                $automatic=$isPayment
                    ? ($transaction->payment?->received_date ?? $transaction->posted_at)->copy()->startOfDay()
                    : null;
            }
        }
        $decision=$plan->saleCompletionDecision;
        $mode=$decision?->mode ?? 'automatic';
        $effective=match($mode){'manual'=>$decision->completion_date,'automatic'=>$automatic,default=>null};
        $group='none';$issue=null;
        if($mode==='excluded') $group='excluded';
        elseif($mode==='deferred') $group='deferred';
        elseif($mode==='manual'){
            // A subsequent ledger change that reopens the balance needs a fresh decision.
            $newRevision=(int)$transactions->filter(fn($t)=>$t->effects->contains(fn($e)=>$e->effect_type===\App\Enums\FinancialEffectType::PurchaseBalance))->max('id');
            if($balance>0 && $newRevision>(int)$decision->financial_revision){$group='review';$issue='Purchase balance reopened after the manual completion decision.';}
            else $group='completed';
        } elseif($automatic && $balance<=0 && !in_array($plan->status,['draft','terminated'],true)) $group='completed';
        elseif(($balance<=0 && $plan->status!=='draft') || $plan->status==='closed' || $plan->closing?->status==='completed'){
            $group='review';$issue=$balance>0 ? 'Purchase balance is outstanding.' : 'No reliable final payoff payment date; confirm completion or exclude.';
        }
        $client=$plan->memberships->whereNull('effective_to')->firstWhere('role','primary')?->client
            ?? $plan->memberships->firstWhere('role','primary')?->client;
        return compact('plan','client','decision','mode','effective','automatic','latestPayment','balance','group','issue');
    }

    public function rows(): Collection {
        return PaymentPlan::query()->includedInReports()->with($this->relations())->get()
            ->map(fn($plan)=>$this->row($plan))->filter(fn($row)=>$row['group']!=='none')
            ->sortBy(fn($row)=>[$row['effective']?->format('Y-m-d') ?? '9999-12-31',$row['plan']->plan_number])->values();
    }
}
