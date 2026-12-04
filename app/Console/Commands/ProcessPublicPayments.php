<?php
namespace App\Console\Commands;
use App\Models\{PublicPayment, PublicPaymentEmail, PublicPaymentAction};
use App\Services\{PublicPaymentEmailService, PublicPaymentService, PublicPaymentActionService};
use Illuminate\Console\Command;
class ProcessPublicPayments extends Command
{
    protected $signature = 'public-payments:process';
    protected $description = 'Reconcile public payments and deliver pending confirmation emails without recharging.';
    public function handle(PublicPaymentService $payments, PublicPaymentEmailService $emails, PublicPaymentActionService $actions): int
    {
        PublicPayment::whereIn('status',['processing','review_required'])->whereNotNull('provider_payment_id')
            ->where('updated_at','<',now()->subMinute())->orderBy('updated_at')->limit(50)->get()
            ->each(function ($payment) use ($payments) { try { $payments->check($payment); } catch (\Throwable $e) { report($e); } });
        PublicPaymentAction::whereIn('status',['processing','pending','unknown'])
            ->where(fn ($q) => $q->where('attempts','<',5)->orWhereNotNull('provider_refund_id')->orWhere('type','cancel'))
            ->where('updated_at','<',now()->subMinute())->orderBy('updated_at')->limit(50)->get()
            ->each(function ($action) use ($actions) { try { $actions->refresh($action); } catch (\Throwable $e) { report($e); } });
        PublicPayment::whereIn('status', ['refund_pending','refund_failed','refunded'])->whereNotNull('payment_id')->whereNull('plan_reversed_at')
            ->orderBy('updated_at')->limit(50)->get()
            ->each(fn ($payment) => app(\App\Services\PublicPaymentAllocationService::class)->reverseRefund($payment));
        PublicPaymentEmail::whereIn('status',['pending','failed'])->where('attempts','<',5)
            ->where(fn ($q) => $q->where('status','pending')->orWhere('updated_at','<',now()->subMinutes(5)))
            ->orderBy('id')->limit(50)->get()->each(fn ($email) => $emails->deliver($email));
        return self::SUCCESS;
    }
}
