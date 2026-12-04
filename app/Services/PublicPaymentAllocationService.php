<?php
namespace App\Services;

use App\Enums\{OverpaymentDisposition, PaymentMethod};
use App\Models\{AdminNotice, Payment, PaymentPlan, PublicPayment, User};
use Illuminate\Support\Facades\{Cache, DB};
use Illuminate\Validation\ValidationException;

class PublicPaymentAllocationService
{
    public function __construct(private readonly PaymentService $payments) {}

    public function assertAvailable(PublicPayment $payment): void
    {
        if ($payment->status !== 'received' || $payment->payment_id || !$payment->received_at
            || $payment->actions()->where('type', 'refund')->where('status', '!=', 'failed')->exists()) {
            throw ValidationException::withMessages(['payment'=>'This payment is already applied, not received, or has a refund in progress.']);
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

    public function apply(PublicPayment $payment, int $planId, int $clientId, OverpaymentDisposition $disposition, User $admin): Payment
    {
        // Share the refund lock: a refund and an allocation must not start together.
        return Cache::lock('public-payment-action:'.$payment->uuid, 60)->block(3, function () use ($payment, $planId, $clientId, $disposition, $admin) {
            $payment = $payment->fresh();
            if ($payment->payment_id) {
                $posted = $payment->planPayment;
                if ($payment->status === 'received' && $posted->financialTransaction->payment_plan_id === $planId && $posted->payer_client_id === $clientId) return $posted;
                throw ValidationException::withMessages(['payment'=>'This payment has already been applied or refunded. Review the linked plan payment.']);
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
            return DB::transaction(function () use ($payment, $planId, $clientId, $disposition, $admin) {
                $payment = PublicPayment::lockForUpdate()->findOrFail($payment->id);
                $this->assertAvailable($payment);
                $plan = $this->plan($planId, $clientId);
                $posted = $this->payments->post($plan, $admin, $payment->amount, 'regular', PaymentMethod::Card,
                    $payment->received_at->toDateString(), $clientId, 'square:'.$payment->provider_payment_id,
                    $disposition, 'public-payment:'.$payment->uuid.':apply',
                    processingFeeAmount: $payment->processing_fee_amount);
                $payment->update(['payment_id'=>$posted->id, 'applied_by_user_id'=>$admin->id, 'applied_at'=>now()]);
                return $posted;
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
                $posted = $payment->planPayment;
                $transaction = $posted->financialTransaction()->lockForUpdate()->firstOrFail();
                if (!$transaction->reversedBy()->exists()) {
                    $admin = User::findOrFail($action->user_id);
                    $this->payments->reverse($posted, $admin, 'Public payment refund accepted by Square: '.$action->provider_refund_id.'. '.$action->reason);
                }
                $payment->update(['plan_reversed_at'=>now(), 'plan_reversal_error'=>null]);
                AdminNotice::firstOrCreate(['public_payment_id'=>$payment->id, 'type'=>'public_payment_plan_reversed'], [
                    'client_id'=>$posted->payer_client_id, 'payment_plan_id'=>$transaction->payment_plan_id,
                    'title'=>'Plan payment reversed after refund',
                    'message'=>'Square accepted the public payment refund request. The linked plan payment of '
                        .\App\Support\Money::format($payment->base_amount).' has been reversed. The refund request includes any processing fee; final status is tracked separately.',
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
