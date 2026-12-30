<?php
namespace App\Services;
use App\Models\{AdminNotice, AppSetting, PublicPayment, PublicPaymentEmail};
use App\Support\Money;
use Illuminate\Support\Facades\{Cache, DB, Http, Log};

class PublicPaymentService
{
    public function submit(array $quote, string $source): PublicPayment
    {
        $payment = Cache::lock('public-pay:'.$quote['uuid'], 30)->block(3, function () use ($quote) {
            if ($existing = PublicPayment::where('uuid', $quote['uuid'])->first()) return $existing;
            return DB::transaction(function () use ($quote) {
                $payment = PublicPayment::firstOrCreate(['uuid'=>$quote['uuid']], [
                    'reservation'=>$quote['reservation'] ?? null, 'payer_name'=>$quote['payer_name'], 'payer_email'=>$quote['payer_email'], 'purpose'=>$quote['purpose'],
                    'base_amount'=>$quote['base_amount'], 'processing_fee_amount'=>$quote['processing_fee_amount'],
                    'amount'=>$quote['amount'], 'card_type'=>$quote['card_type'], 'fee_rules'=>$quote['fee_rules'],
                    'environment'=>$quote['environment'], 'location_id'=>$quote['location_id'], 'status'=>'processing',
                ]);
                if ($payment->wasRecentlyCreated && !empty($quote['admin_user_id'])) {
                    \App\Models\AuditLog::create([
                        'actor_type'=>'administrator', 'actor_user_id'=>$quote['admin_user_id'],
                        'event'=>'payment.admin_general_initiated', 'auditable_type'=>PublicPayment::class, 'auditable_id'=>$payment->id,
                        'after_values'=>['amount'=>$payment->amount, 'processing_fee_waived'=>$quote['admin_fee_waived'] ?? false],
                    ]);
                }
                return $payment;
            });
        });
        if (! $payment->wasRecentlyCreated) return $payment;
        try {
            $response = $this->api($payment)->post($this->url($payment), [
                'source_id'=>$source, 'idempotency_key'=>$payment->uuid, 'reference_id'=>$payment->uuid,
                'amount_money'=>['amount'=>$payment->amount, 'currency'=>'USD'],
                'location_id'=>$payment->location_id, 'autocomplete'=>true,
                'note'=>'MohaveDeals public payment', 'buyer_email_address'=>$payment->payer_email,
            ]);
            if (! $response->successful()) {
                Log::warning('Square public payment failed.', [
                    'payment_uuid'=>$payment->uuid, 'http_status'=>$response->status(),
                    'errors'=>collect($response->json('errors', []))->map(fn ($error) => \Illuminate\Support\Arr::only($error, ['category','code','field']))->all(),
                ]);
                if ($response->serverError() || $response->status() === 408) return $this->review($payment);
                $declined = collect($response->json('errors', []))->contains(fn ($e) => in_array($e['code'] ?? '', ['CARD_DECLINED','GENERIC_DECLINE','INSUFFICIENT_FUNDS','TRANSACTION_LIMIT','CARD_NOT_SUPPORTED'], true));
                return $this->failed($payment, $declined
                    ? 'Your card was declined. Try another card or contact your bank.'
                    : "Your payment didn't go through. Check your card details or try another card.");
            }
            $provider = $response->json('payment', []);
            $result = $this->reconcile($payment, $provider);
            if (in_array($result->status, ['received','failed'], true)) return $result;
            Log::warning('Square public payment completion unconfirmed.', [
                'payment_uuid'=>$payment->uuid, 'provider_status'=>$provider['status'] ?? null,
            ]);
            return $this->review($result);
        } catch (\Throwable $exception) {
            report($exception);
            return $this->review($payment);
        }
    }

    public function reconcile(PublicPayment $payment, array $provider): PublicPayment
    {
        return DB::transaction(function () use ($payment, $provider) {
            $locked = PublicPayment::lockForUpdate()->findOrFail($payment->id);
            if (in_array($locked->status,['received','refund_pending','refund_failed','refunded','canceled'],true)) return $locked;
            if (! $this->matches($locked, $provider)) return $this->review($locked);
            $locked->update(['provider_payment_id'=>$provider['id']]);
            if (in_array($provider['status'] ?? '', ['CANCELED','FAILED'], true)) {
                return $this->failed($locked, 'This card payment did not go through. You can start a new payment.');
            }
            if (($provider['status'] ?? '') === 'APPROVED') {
                $locked->update(['status_message'=>'Square authorized this payment, but it has not been captured. A pending hold may appear on your card. Please check your card charges before trying again.']);
                return $locked;
            }
            if (($provider['status'] ?? '') !== 'COMPLETED') return $locked;
            $locked->update(['status'=>'received', 'received_at'=>now(), 'status_message'=>null]);
            AdminNotice::firstOrCreate(['public_payment_id'=>$locked->id, 'type'=>'public_payment_received'], [
                'title'=>'Public payment received - '.Money::format($locked->amount),
                'message'=>$locked->payer_name.' paid '.Money::format($locked->base_amount).' plus '.Money::format($locked->processing_fee_amount).' processing fee. Purpose: '.$locked->purpose,
            ]);
            AdminNotice::where('public_payment_id',$locked->id)->where('type','public_payment_review')->update(['dismissed_at'=>now()]);
            $recipients = ['payer'=>$locked->payer_email];
            $settings = app(PublicPaymentSettings::class);
            if ($settings->values()['admin_email'] && filter_var($settings->adminEmail(), FILTER_VALIDATE_EMAIL)) $recipients['admin'] = $settings->adminEmail();
            foreach ($recipients as $audience=>$email) PublicPaymentEmail::firstOrCreate(
                ['public_payment_id'=>$locked->id, 'audience'=>$audience], ['recipient'=>$email]);
            return $locked;
        }, 3);
    }

    public function review(PublicPayment $payment): PublicPayment
    {
        return DB::transaction(function () use ($payment) {
            $locked = PublicPayment::lockForUpdate()->findOrFail($payment->id);
            if (in_array($locked->status,['received','refund_pending','refund_failed','refunded','canceled'],true)) return $locked;
            $locked->update(['status'=>'review_required', 'status_message'=>"We couldn't confirm your payment. Your card may have been charged - please check your card charges before trying again."]);
            AdminNotice::firstOrCreate(['public_payment_id'=>$locked->id, 'type'=>'public_payment_review'], [
                'title'=>'Public payment needs review', 'message'=>'Check Square before retrying or recording this payment. Payer: '.$locked->payer_name.'. Total: '.Money::format($locked->amount).'. Reference: '.$locked->uuid,
            ]);
            return $locked;
        }, 3);
    }

    private function failed(PublicPayment $payment, string $message): PublicPayment
    {
        PublicPayment::whereKey($payment->id)->whereNotIn('status',['received','refund_pending','refund_failed','refunded','canceled'])->update(['status'=>'failed', 'status_message'=>$message]);
        return $payment->fresh();
    }
    private function matches(PublicPayment $payment, array $provider): bool
    {
        return filled($provider['id'] ?? null)
            && ($provider['reference_id'] ?? null) === $payment->uuid
            && (int) ($provider['amount_money']['amount'] ?? 0) === $payment->amount
            && ($provider['amount_money']['currency'] ?? '') === 'USD'
            && ($provider['location_id'] ?? '') === $payment->location_id
            && (! $payment->provider_payment_id || $payment->provider_payment_id === $provider['id']);
    }
    private function api(PublicPayment $payment)
    {
        return Http::withToken(AppSetting::encryptedValueFor('square_api_secret'))->withHeaders(['Square-Version'=>'2026-07-15'])->connectTimeout(5)->timeout(20);
    }
    private function url(PublicPayment $payment): string
    {
        return ($payment->environment === 'live' ? 'https://connect.squareup.com' : 'https://connect.squareupsandbox.com').'/v2/payments';
    }
    public function check(PublicPayment $payment): PublicPayment
    {
        if (! $payment->provider_payment_id) return $this->review($payment);
        $response = $this->api($payment)->get($this->url($payment).'/'.rawurlencode($payment->provider_payment_id));
        if (! $response->successful()) throw new \RuntimeException('Square status check failed (HTTP '.$response->status().').');
        return $this->reconcile($payment,$response->json('payment',[]));
    }
}
