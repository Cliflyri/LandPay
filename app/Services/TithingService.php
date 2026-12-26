<?php
namespace App\Services;

use App\Models\FinancialTransaction;
use App\Models\InvoiceItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class TithingService
{
    public function summary(): array
    {
        if (!Schema::hasTable('tithe_tracking')) return ['started'=>false, 'balance'=>0, 'due'=>false];
        return DB::transaction(function () {
            $state = DB::table('tithe_tracking')->where('id',1)->lockForUpdate()->first();
            if (!$state->started_at) return ['started'=>false, 'balance'=>0, 'due'=>false];
            $this->sync($state);
            $state = DB::table('tithe_tracking')->first();
            $entries = DB::table('tithe_entries')->where('historical',false);
            $balance = (int)(clone $entries)->sum('remaining');
            $anchor = $state->outstanding_since;
            return [
                'started'=>true, 'state'=>$state, 'balance'=>$balance,
                'due'=>$balance > 0 && $anchor && Carbon::parse($anchor)->addWeek()->lte(now()),
                'month'=>(int)(clone $entries)->whereBetween('income_date',[now()->startOfMonth()->toDateString(),now()->endOfMonth()->toDateString()])->sum('accrued'),
                'year'=>(int)(clone $entries)->whereYear('income_date',now()->year)->sum('accrued'),
                'total'=>(int)(clone $entries)->sum('accrued'),
                'pending'=>(clone $entries)->whereNotNull('reversal_detected_at')->whereNull('reviewed_at')->count(),
            ];
        });
    }

    public function start(): void
    {
        DB::transaction(function () {
            $state = DB::table('tithe_tracking')->where('id',1)->lockForUpdate()->first();
            if ($state->started_at) return;
            DB::table('tithe_tracking')->where('id',1)->update(['started_at'=>now()]);
            $state->started_at = now()->toDateTimeString();
            $this->sync($state, true);
            DB::table('tithe_tracking')->where('id',1)->update([
                'historical_estimate'=>(int)DB::table('tithe_entries')->where('historical',true)->sum('accrued'),
            ]);
        });
    }

    // Snapshot each financial source once. A received date is not a processing cursor:
    // backdated payments entered after activation still accrue.
    private function sync(object $state, bool $initial = false): void
    {
        FinancialTransaction::query()->whereIn('type',['payment','credit_application'])
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('tithe_entries')->whereColumn('tithe_entries.financial_transaction_id','financial_transactions.id'))
            ->with(['payment.allocations.invoiceItem.sourceTransaction','effects.invoiceItem.sourceTransaction','paymentPlan','reversedBy'])
            ->orderBy('id')->chunkById(250,function ($transactions) use ($state,$initial) {
                foreach ($transactions as $transaction) {
                    $historical = $initial || $transaction->posted_at->lt(Carbon::parse($state->started_at));
                    $income = $transaction->reversedBy ? 0 : $this->eligibleIncome($transaction);
                    $accrued = intdiv($income + 5,10); // Round 10% once per source, in integer cents.
                    $date = $transaction->payment?->received_date ?? $transaction->posted_at;
                    DB::table('tithe_entries')->insert([
                        'financial_transaction_id'=>$transaction->id,
                        'income_date'=>($historical ? $date : $date->max(Carbon::parse($state->started_at)))->toDateString(),
                        'description'=>($transaction->paymentPlan?->plan_number ?? 'Plan').' ? '.($transaction->description ?? 'Income'),
                        'income'=>$income, 'accrued'=>$accrued, 'remaining'=>$historical ? 0 : $accrued,
                        'historical'=>$historical, 'created_at'=>now(),
                    ]);
                }
            });
        $reversed = DB::table('tithe_entries as e')
            ->join('financial_transactions as r','r.reversal_of_transaction_id','=','e.financial_transaction_id')
            ->where('e.historical',false)->where('e.accrued','>',0)->whereNull('e.reversal_detected_at')->pluck('e.id');
        if ($reversed->isNotEmpty()) DB::table('tithe_entries')->whereIn('id',$reversed)->update(['reversal_detected_at'=>now()]);
        $balance = (int)DB::table('tithe_entries')->where('historical',false)->sum('remaining');
        if ($balance > 0 && !$state->outstanding_since) {
            // Use source posting time so opening the dashboard late does not postpone a notice.
            $first = DB::table('tithe_entries as e')->join('financial_transactions as t','t.id','=','e.financial_transaction_id')
                ->where('e.remaining','>',0)->min('t.posted_at');
            $anchor = Carbon::parse($first)->max(Carbon::parse($state->started_at));
            if ($state->last_recorded_at) $anchor = $anchor->max(Carbon::parse($state->last_recorded_at));
            DB::table('tithe_tracking')->where('id',1)->update(['outstanding_since'=>$anchor]);
        }
    }

    private function eligibleItem(?InvoiceItem $item): bool
    {
        if (!$item) return false;
        if ($item->item_type->value === 'property_tax') return false;
        $description = strtolower(trim($item->description ?? ''));
        if (preg_match('/^([0-9]{4}\s+)?property\s+tax(es)?(\s+[0-9]{4})?$/',$description)) return false;
        if ($description === 'processing fee' || str_starts_with($item->sourceTransaction?->idempotency_key ?? '', 'square-processing-fee:')) return false;
        return true;
    }

    private function eligibleIncome(FinancialTransaction $transaction): int
    {
        if ($transaction->payment) {
            return (int)$transaction->payment->allocations->sum(function ($allocation) {
                return match ($allocation->allocation_type->value) {
                    'service_fee','purchase_balance'=>(int)$allocation->amount,
                    'invoice_item'=>$this->eligibleItem($allocation->invoiceItem) ? (int)$allocation->amount : 0,
                    default=>0, // Processing fees and unapplied credit never accrue.
                };
            });
        }
        return (int)$transaction->effects->sum(fn($effect)=>
            $effect->effect_type->value === 'invoice_due' && $effect->amount_delta < 0 && $this->eligibleItem($effect->invoiceItem)
                ? -(int)$effect->amount_delta : 0);
    }

    public function record(int $amount, string $key, int $userId, ?string $note): void
    {
        DB::transaction(function () use ($amount,$key,$userId,$note) {
            DB::table('tithe_tracking')->where('id',1)->lockForUpdate()->first();
            if (DB::table('tithe_records')->where('submission_key',$key)->exists()) return;
            $summary = $this->summary();
            if (!$summary['started']) throw ValidationException::withMessages(['amount'=>'Start tracking first.']);
            if ($summary['pending']) throw ValidationException::withMessages(['amount'=>'Review reversed income below before recording a tithe.']);
            if ($amount <= 0) throw ValidationException::withMessages(['amount'=>'Enter an amount greater than zero.']);
            $before = $summary['balance'];
            $after = max(0,$before-$amount);
            $id = DB::table('tithe_records')->insertGetId([
                'submission_key'=>$key,'amount'=>$amount,'balance_before'=>$before,'balance_after'=>$after,
                'created_by'=>$userId,'note'=>$note,'created_at'=>now(),
            ]);
            $remaining = min($before,$amount);
            foreach (DB::table('tithe_entries')->where('remaining','>',0)->orderBy('income_date')->orderBy('id')->get() as $entry) {
                if ($remaining <= 0) break;
                $used = min($remaining,$entry->remaining);
                DB::table('tithe_record_entries')->insert(['tithe_record_id'=>$id,'tithe_entry_id'=>$entry->id,'amount'=>$used]);
                DB::table('tithe_entries')->where('id',$entry->id)->decrement('remaining',$used);
                $remaining -= $used;
            }
            DB::table('tithe_tracking')->where('id',1)->update([
                'last_recorded_at'=>now(),'outstanding_since'=>$after > 0 ? now() : null,
            ]);
        });
    }

    public function review(int $id, int $userId): void
    {
        DB::transaction(function () use ($id,$userId) {
            DB::table('tithe_tracking')->where('id',1)->lockForUpdate()->first();
            $this->summary();
            $entry = DB::table('tithe_entries')->where('id',$id)->where('historical',false)
                ->whereNotNull('reversal_detected_at')->whereNull('reviewed_at')->first();
            if (!$entry) return;
            // Preserve recorded giving; remove only the unpaid accrual from this source.
            DB::table('tithe_entries')->where('id',$id)->update([
                'remaining'=>0,'reviewed_at'=>now(),'reviewed_by'=>$userId,
            ]);
            if (!DB::table('tithe_entries')->where('remaining','>',0)->exists())
                DB::table('tithe_tracking')->where('id',1)->update(['outstanding_since'=>null]);
        });
    }
}
