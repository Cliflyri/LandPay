<?php
namespace App\Services;
use App\Models\{AdminNotice, AppSetting, PublicPayment, PublicPaymentAction, PublicPaymentEmail, User};
use Illuminate\Support\Facades\{Cache, DB, Http, Log};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PublicPaymentActionService
{
    private function api()
    {
        return Http::withToken(AppSetting::encryptedValueFor('square_api_secret'))
            ->withHeaders(['Square-Version'=>'2026-07-15'])->connectTimeout(5)->timeout(15);
    }
    private function base(PublicPayment $payment): string
    {
        return ($payment->environment === 'live' ? 'https://connect.squareup.com' : 'https://connect.squareupsandbox.com').'/v2';
    }
    private function matches(PublicPayment $payment, array $provider): bool
    {
        return filled($payment->provider_payment_id)
            && ($provider['id'] ?? '') === $payment->provider_payment_id
            && ($provider['reference_id'] ?? '') === $payment->uuid
            && ($provider['location_id'] ?? '') === $payment->location_id
            && ($provider['amount_money']['amount'] ?? 0) === $payment->amount
            && ($provider['amount_money']['currency'] ?? '') === 'USD';
    }
    public function snapshot(PublicPayment $payment): array
    {
        if (! $payment->provider_payment_id) return [];
        $response = $this->api()->get($this->base($payment).'/payments/'.rawurlencode($payment->provider_payment_id));
        if (! $response->successful() || ! $this->matches($payment, $response->json('payment', []))) {
            throw new \RuntimeException('Could not verify this payment with Square.');
        }
        return $response->json('payment');
    }
    public function eligible(PublicPayment $payment, array $provider): ?string
    {
        if (! $this->matches($payment,$provider)) return null;
        $type = match ($provider['status'] ?? '') {
            'APPROVED'=>'cancel',
            'COMPLETED'=>empty($provider['refund_ids']) && (int)($provider['refunded_money']['amount'] ?? 0) === 0
                && ($provider['source_type'] ?? '') === 'CARD'
                && (!isset($provider['created_at']) || \Illuminate\Support\Carbon::parse($provider['created_at'])->gt(now()->subYear()))
                ? 'refund' : null,
            default=>null,
        };
        return $type && ! $payment->actions()->where('type',$type)->exists() ? $type : null;
    }
    public function execute(PublicPayment $payment, string $type, User $admin, string $reason): PublicPaymentAction
    {
        return Cache::lock('public-payment-action:'.$payment->uuid,60)->block(3,function () use ($payment,$type,$admin,$reason) {
            if ($existing = $payment->actions()->where('type',$type)->first()) return $existing;
            $provider = $this->snapshot($payment);
            if ($this->eligible($payment,$provider) !== $type) {
                throw ValidationException::withMessages(['action'=>'Square no longer shows this action as available. Refresh the payment details.']);
            }
            $uuid = (string)Str::uuid();
            $payload = $type === 'refund' ? [
                'idempotency_key'=>$uuid,'payment_id'=>$payment->provider_payment_id,
                'amount_money'=>['amount'=>$payment->amount,'currency'=>'USD'],'reason'=>$reason,
            ] : null;
            if ($payload && filled($provider['version_token'] ?? null)) $payload['payment_version_token'] = $provider['version_token'];
            $action = $payment->actions()->create([
                'uuid'=>$uuid,'type'=>$type,'user_id'=>$admin->id,'admin_name'=>$admin->name,
                'amount'=>$payment->amount,'reason'=>$reason,'request_payload'=>$payload,
            ]);
            return $this->process($action);
        });
    }
    // The scheduler resumes only already-confirmed actions, with the original refund idempotency key and body.
    public function refresh(PublicPaymentAction $action): PublicPaymentAction
    {
        return Cache::lock('public-payment-action:'.$action->payment->uuid,60)->block(3,
            fn () => $this->process($action->fresh()));
    }
    private function process(PublicPaymentAction $action): PublicPaymentAction
    {
        if (in_array($action->status,['completed','failed'],true)) return $action;
        $payment = $action->payment;
        try {
            if ($action->type === 'cancel') {
                $provider = $this->snapshot($payment);
                if (($provider['status'] ?? '') === 'CANCELED') return $this->finish($action,'completed','Square confirmed the authorization was canceled.');
                if (($provider['status'] ?? '') !== 'APPROVED') return $this->finish($action,'failed','Authorization is no longer cancelable. Check Square status.');
                if ($action->attempts >= 5) return $action;
                $action->increment('attempts');
                $response = $this->api()->withBody('{}','application/json')->post(
                    $this->base($payment).'/payments/'.rawurlencode($payment->provider_payment_id).'/cancel');
                if ($response->successful() && $this->matches($payment,$response->json('payment',[]))
                    && $response->json('payment.status') === 'CANCELED') {
                    return $this->finish($action,'completed','Square confirmed the authorization was canceled.');
                }
            } else {
                if ($action->provider_refund_id) {
                    $response = $this->api()->get($this->base($payment).'/refunds/'.rawurlencode($action->provider_refund_id));
                } else {
                    if ($action->attempts >= 5) return $action;
                    $action->increment('attempts');
                    $response = $this->api()->post($this->base($payment).'/refunds',$action->request_payload);
                }
                if ($response->successful()) return $this->reconcileRefund($action,$response->json('refund',[]));
            }
            $codes = collect($response->json('errors',[]))->pluck('code')->filter()->implode(', ');
            Log::warning('Square public payment action failed.', ['action_uuid'=>$action->uuid,'http_status'=>$response->status(),'codes'=>$codes]);
            // A failed lookup does not mean the original operation failed.
            $definitive = !$action->provider_refund_id && $response->clientError() && !in_array($response->status(),[408,429],true);
            return $this->finish($action,$definitive ? 'failed' : 'unknown',
                $definitive ? 'Square rejected the request: '.($codes ?: 'request error') : 'Result not confirmed. LandPay will check again; do not repeat this action in Square yet.');
        } catch (\Throwable $exception) {
            report($exception);
            return $this->finish($action,'unknown','Result not confirmed. LandPay will check again; do not repeat this action in Square yet.');
        }
    }
    public function reconcileRefund(PublicPaymentAction $action, array $refund): PublicPaymentAction
    {
        $payment = $action->payment;
        if (!filled($refund['id'] ?? null) || ($refund['payment_id'] ?? '') !== $payment->provider_payment_id
            || ($refund['location_id'] ?? '') !== $payment->location_id
            || ($refund['amount_money']['amount'] ?? 0) !== $action->amount
            || ($refund['amount_money']['currency'] ?? '') !== 'USD'
            || ($action->provider_refund_id && $action->provider_refund_id !== $refund['id'])) {
            return $this->finish($action,'unknown','Refund details could not be verified. Check Square before taking further action.');
        }
        $action->update(['provider_refund_id'=>$refund['id']]);
        return match ($refund['status'] ?? '') {
            'COMPLETED'=>$this->finish($action,'completed','Square confirmed the full refund, including the processing fee.'),
            'FAILED','REJECTED'=>$this->finish($action,'failed','Square reports the refund '.strtolower($refund['status']).'.'),
            'PENDING'=>$this->finish($action,'pending','Refund requested. Square accepted the refund and is processing the return to the card.'),
            default=>$this->finish($action,'unknown','Square has not confirmed the refund result.'),
        };
    }
    private function finish(PublicPaymentAction $action, string $status, string $message): PublicPaymentAction
    {
        $result = DB::transaction(function () use ($action,$status,$message) {
            $locked = PublicPaymentAction::lockForUpdate()->findOrFail($action->id);
            if ($locked->status === 'completed') return $locked;
            $payment = PublicPayment::lockForUpdate()->findOrFail($locked->public_payment_id);
            // Preserve acceptance through later lookup failures and migrate existing pending refunds on their next check.
            $acceptedRefund = $locked->type === 'refund' && $locked->provider_refund_id
                && (in_array($status, ['pending','completed'], true) || $locked->status === 'pending'
                    || in_array($payment->status, ['refund_pending','refund_failed','refunded'], true));
            $locked->update(['status'=>$status,'result'=>Str::limit($message,250),'completed_at'=>$status === 'completed' ? now() : null]);
            if ($acceptedRefund && $status !== 'completed') {
                $failed = $status === 'failed';
                $payment->update([
                    'status'=>$failed ? 'refund_failed' : 'refund_pending',
                    'status_message'=>$failed
                        ? 'Square could not complete the refund. Please contact us so we can resolve it.'
                        : 'Refund requested. Square accepted the refund. Your bank may take time to show the credit.',
                ]);
                if ($status === 'pending') PublicPaymentEmail::firstOrCreate(
                    ['public_payment_id'=>$payment->id,'audience'=>'refund_req'],['recipient'=>$payment->payer_email]);
                if ($failed) {
                    $message .= ' The refund needs resolution. Do not restore the plan payment automatically; review the refund and plan accounting status.';
                    $locked->update(['result'=>Str::limit($message,250)]);
                }
            }
            if ($status === 'completed') {
                $payment->update(['status'=>$locked->type === 'refund' ? 'refunded' : 'canceled','status_message'=>$message]);
                AdminNotice::where('public_payment_id',$payment->id)->whereIn('type',['public_payment_review','public_action_'.$locked->type])->update(['dismissed_at'=>now()]);
                AdminNotice::firstOrCreate(['public_payment_id'=>$payment->id,'type'=>'public_payment_'.$locked->type.'_completed'],[
                    'title'=>$locked->type === 'refund' ? 'Public payment refunded' : 'Public authorization canceled',
                    'message'=>$message.' Reference: '.$payment->uuid.'. Requested by '.$locked->admin_name.'.',
                ]);
                if ($locked->type === 'refund') PublicPaymentEmail::firstOrCreate(
                    ['public_payment_id'=>$payment->id,'audience'=>'refund'],['recipient'=>$payment->payer_email]);
            } elseif (in_array($status,['failed','unknown'],true)) {
                AdminNotice::updateOrCreate(['public_payment_id'=>$payment->id,'type'=>'public_action_'.$locked->type],[
                    'title'=>$acceptedRefund && $status === 'failed' ? 'Refund failed - action required' : 'Public payment '.$locked->type.' needs review',
                    'message'=>$message.' Reference: '.$payment->uuid,'dismissed_at'=>null,
                    'client_id'=>$payment->planPayment?->payer_client_id,
                    'payment_plan_id'=>$payment->planPayment?->financialTransaction->payment_plan_id,
                ]);
            }
            return $locked;
        },3);
        if ($result->type === 'refund') {
            app(PublicPaymentAllocationService::class)->reverseRefund($result->payment);
            // Send acceptance or immediate completion now; delivery failures use the existing outbox.
            $audience = $result->status === 'completed' ? 'refund' : 'refund_req';
            $email = $result->payment->emails()->where('audience',$audience)->where('status','pending')->first();
            if ($email) app(PublicPaymentEmailService::class)->deliver($email);
        }
        return $result;
    }
}
