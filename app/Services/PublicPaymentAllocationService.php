<?php
namespace App\Services;

use App\Enums\{OverpaymentDisposition, PaymentMethod};
use App\Models\{AdminNotice, Payment, PaymentPlan, PublicPayment, PublicPaymentApplication, User};
use Illuminate\Support\Facades\{Cache, DB};
use Illuminate\Validation\ValidationException;

class PublicPaymentAllocationService
{
    public function __construct(private readonly PaymentService $payments) {}

    public function assertAvailable(PublicPayment $payment): void
    {
        if ($payment->status !== 'received' || $payment->remainingAmount() <= 0 || !$payment->received_at
            || $payment->actions()->where('type', 'refund')->where('status', '!=', 'failed')->exists()) {
            throw ValidationException::withMessages(['payment'=>'This payment has no unapplied funds, is not received, or has a refund in progress.']);
        }
    }

    public function plan(int $planId, int $clientId): PaymentPlan
    {
        $plan = PaymentPlan::whereKey($planId)->whereIn('status', ['active', 'paused'])
            ->whereHas('memberships', fn ($q) => $q->where('client_id', $clientId)
                ->whereNull('effective_to')->whereDate('effective_from', '<=', today())
                ->whereHas('client', fn ($q) => $q->whereNull('archived_at')))->first();
        if (!$plan) throw ValidationException::withMessages(['plan'=>'Choose a current client and an active or paused plan.']);
        return $plan;
    }

    public function apply(PublicPayment $payment, int $planId, int $clientId, OverpaymentDisposition $disposition, User $admin, int $amount, string $requestKey): Payment
    {
        return Cache::lock('public-payment-action:'.$payment->uuid, 60)->block(3, function () use ($payment, $planId, $clientId, $disposition, $admin, $amount, $requestKey) {
            $payment = $payment->fresh();
            if ($existing = PublicPaymentApplication::where('request_key', $requestKey)->first()) {
                $posted = $existing->payment;
                if ($payment->status === 'received' && $existing->public_payment_id === $payment->id && $existing->amount === $amount
                    && $posted->financialTransaction->payment_plan_id === $planId && $posted->payer_client_id === $clientId) return $posted;
                throw ValidationException::withMessages(['payment'=>'This application reference was already used. Refresh the preview.']);
            }
            $this->assertAvailable($payment);
            try {
                $provider = app(PublicPaymentActionService::class)->snapshot($payment);
            } catch (\Throwable $e) {
                report($e);
                throw ValidationException::withMessages(['payment'=>'Could not check Square. Nothing was applied. Please try again.']);
            }
            if (($provider['status'] ?? '') !== 'COMPLETED' || !empty($provider['refund_ids'])
                || (int)($provider['refunded_money']['amount'] ?? 0) !== 0) {
                throw ValidationException::withMessages(['payment'=>'Square does not show an unrefunded, completed payment. Nothing was applied.']);
            }
            return DB::transaction(function () use ($payment, $planId, $clientId, $disposition, $admin, $amount, $requestKey) {
                $payment = PublicPayment::lockForUpdate()->findOrFail($payment->id);
                if ($existing = $payment->applications()->where('request_key', $requestKey)->first()) {
                    $posted = $existing->payment;
                    if ($payment->status === 'received' && $existing->amount === $amount && $posted->financialTransaction->payment_plan_id === $planId && $posted->payer_client_id === $clientId) return $posted;
                    throw ValidationException::withMessages(['payment'=>'This application reference was already used. Refresh the preview.']);
                }
                $this->assertAvailable($payment);
                if ($amount <= 0 || $amount > $payment->remainingAmount()) {
                    throw ValidationException::withMessages(['amount'=>'Enter an amount no greater than the remaining unapplied balance. Refresh the preview.']);
                }
                $plan = $this->plan($planId, $clientId);
                $fee = $payment->processing_fee_amount - (int) $payment->applications()->whereNull('canceled_at')->sum('processing_fee_amount');
                $posted = $this->payments->post($plan, $admin, $amount + $fee, 'regular', PaymentMethod::Card,
                    $payment->received_at->toDateString(), $clientId, 'square:'.$payment->provider_payment_id,
                    $disposition, 'public-payment:'.$payment->uuid.':apply:'.$requestKey, processingFeeAmount: $fee);
                $payment->applications()->create([
                    'payment_id'=>$posted->id, 'request_key'=>$requestKey, 'amount'=>$amount, 'processing_fee_amount'=>$fee,
                    'applied_by_user_id'=>$admin->id, 'applied_at'=>now(),
                ]);
                // Retain the original link for existing notices and historical integrations.
                if (!$payment->payment_id) $payment->update(['payment_id'=>$posted->id, 'applied_by_user_id'=>$admin->id, 'applied_at'=>now()]);
                return $posted;
            }, 3);
        });
    }

    public function cancel(PublicPayment $payment, PublicPaymentApplication $application, User $admin, string $reason): void
    {
        abort_unless($application->public_payment_id === $payment->id, 404);
        if (trim($reason) === '') throw ValidationException::withMessages(['reason'=>'A cancellation reason is required.']);
        Cache::lock('public-payment-action:'.$payment->uuid, 60)->block(3, function () use ($payment, $application, $admin, $reason) {
            DB::transaction(function () use ($payment, $application, $admin, $reason) {
                $payment = PublicPayment::lockForUpdate()->findOrFail($payment->id);
                $application = PublicPaymentApplication::lockForUpdate()->findOrFail($application->id);
                if ($application->canceled_at) return;
                if ($application->amount <= 0 || $payment->status !== 'received'
                    || $payment->actions()->where('type', 'refund')->where('status', '!=', 'failed')->exists()) {
                    throw ValidationException::withMessages(['payment'=>'This allocation cannot be canceled while a refund is pending or after the payment is refunded.']);
                }
                $posted = $application->payment;
                $plan = PaymentPlan::lockForUpdate()->findOrFail($posted->financialTransaction->payment_plan_id);
                $credit = (int) $posted->allocations()->where('allocation_type', 'client_credit')->sum('amount');
                if ($credit > app(FinancialBalanceService::class)->clientCredit($plan)) {
                    throw ValidationException::withMessages(['payment'=>'Credit from this allocation has already been used or transferred. Reconcile that credit before canceling this allocation. Nothing was changed.']);
                }
                $this->payments->reverse($posted, $admin, 'Cancel public payment allocation: '.trim($reason));
                $application->update(['canceled_at'=>now(), 'canceled_by_user_id'=>$admin->id, 'cancellation_reason'=>trim($reason)]);
                if ($application->processing_fee_amount > 0) {
                    $feePayment = $this->payments->retainPublicProcessingFee($posted, $admin, $application->processing_fee_amount,
                        'public-payment:'.$payment->uuid.':retained-fee:'.$application->id);
                    $payment->applications()->create([
                        'payment_id'=>$feePayment->id, 'request_key'=>(string) \Illuminate\Support\Str::uuid(),
                        'amount'=>0, 'processing_fee_amount'=>$application->processing_fee_amount,
                        'applied_by_user_id'=>$admin->id, 'applied_at'=>now(),
                    ]);
                }
            }, 3);
        });
    }

    // Square acceptance is saved first. A failed ledger reversal retries here, never at Square.
    public function reverseRefund(PublicPayment $payment): void
    {
        try {
            DB::transaction(function () use ($payment) {
                $payment = PublicPayment::lockForUpdate()->findOrFail($payment->id);
                if (!in_array($payment->status, ['refund_pending','refund_failed','refunded'], true) || !$payment->payment_id || $payment->plan_reversed_at) return;
                $action = $payment->actions()->where('type', 'refund')->whereNotNull('provider_refund_id')->firstOrFail();
                $admin = User::findOrFail($action->user_id);
                $applications = $payment->applications()->whereNull('canceled_at')->orderBy('id')->get();
                foreach ($applications as $application) {
                    $posted = $application->payment;
                    $transaction = $posted->financialTransaction()->lockForUpdate()->firstOrFail();
                    if (!$transaction->reversedBy()->exists()) {
                        $this->payments->reverse($posted, $admin, 'Public payment refund accepted by Square: '.$action->provider_refund_id.'. '.$action->reason);
                    }
                    $application->update(['canceled_at'=>now(), 'canceled_by_user_id'=>$admin->id,
                        'cancellation_reason'=>'Full refund accepted by Square: '.$action->provider_refund_id]);
                }
                $payment->update(['plan_reversed_at'=>now(), 'plan_reversal_error'=>null]);
                AdminNotice::firstOrCreate(['public_payment_id'=>$payment->id, 'type'=>'public_payment_plan_reversed'], [
                    'client_id'=>$payment->planPayment?->payer_client_id,
                    'payment_plan_id'=>$payment->planPayment?->financialTransaction->payment_plan_id,
                    'title'=>'Plan payments reversed after refund',
                    'message'=>'Square accepted the public payment refund request. All active allocations and any recorded processing fee have been reversed. Final refund status is tracked separately.',
                ]);
                AdminNotice::where('public_payment_id', $payment->id)->where('type', 'public_payment_plan_reversal')
                    ->update(['dismissed_at'=>now()]);
            }, 3);
        } catch (\Throwable $e) {
            report($e);
            $message = 'Square accepted the refund, but the plan reversal needs attention. LandPay will retry the accounting update; do not refund again.';
            $payment->update(['plan_reversal_error'=>$message]);
            AdminNotice::updateOrCreate(['public_payment_id'=>$payment->id, 'type'=>'public_payment_plan_reversal'],
                ['title'=>'Refund needs plan reversal', 'message'=>$message.' Reference: '.$payment->uuid, 'dismissed_at'=>null]);
        }
    }
}
