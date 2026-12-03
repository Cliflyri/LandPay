<?php
namespace App\Services;
use App\Models\{AdminNotice, AppSetting, PublicPayment, PublicPaymentEmail};
use App\Support\Money;
use Illuminate\Support\Facades\{Cache, DB, Http};
use Illuminate\Validation\ValidationException;

class PublicPaymentService
{
    public function submit(array $quote, string $source): PublicPayment
    {
        $payment = Cache::lock('public-pay:'.hash('sha256', $quote['payer_email']), 30)->block(3, function () use ($quote) {
            if ($existing = PublicPayment::where('uuid', $quote['uuid'])->first()) return $existing;
            if (PublicPayment::where('payer_email', $quote['payer_email'])->whereIn('status', ['processing','review_required'])->exists()) {
                throw ValidationException::withMessages(['payment'=>'A payment with this email is still being checked. Please check your card charges before trying again.']);
            }
            return PublicPayment::firstOrCreate(['uuid'=>$quote['uuid']], [
                'payer_name'=>$quote['payer_name'], 'payer_email'=>$quote['payer_email'], 'purpose'=>$quote['purpose'],
                'base_amount'=>$quote['base_amount'], 'processing_fee_amount'=>$quote['processing_fee_amount'],
                'amount'=>$quote['amount'], 'card_type'=>$quote['card_type'], 'fee_rules'=>$quote['fee_rules'],
                'environment'=>$quote['environment'], 'location_id'=>$quote['location_id'], 'status'=>'processing',
            ]);
        });
        if (! $payment->wasRecentlyCreated) return $payment;
        try {
            $response = $this->api($payment)->post($this->url($payment), [
                'source_id'=>$source, 'idempotency_key'=>$payment->uuid, 'reference_id'=>$payment->uuid,
                'amount_money'=>['amount'=>$payment->amount, 'currency'=>'USD'],
                'location_id'=>$payment->location_id, 'autocomplete'=>false,
                'note'=>'MohaveDeals public payment', 'buyer_email_address'=>$payment->payer_email,
            ]);
            if (! $response->successful()) {
                if ($response->serverError() || $response->status() === 408) return $this->review($payment);
                $declined = collect($response->json('errors', []))->contains(fn ($e) => in_array($e['code'] ?? '', ['CARD_DECLINED','GENERIC_DECLINE','INSUFFICIENT_FUNDS','TRANSACTION_LIMIT','CARD_NOT_SUPPORTED'], true));
                return $this->failed($payment, $declined
                    ? 'Your card was declined. Try another card or contact your bank.'
                    : "Your payment didn't go through. Check your card details or try another card.");
            }
            $cardPayment = $response->json('payment', []);
            if (($cardPayment['status'] ?? '') !== 'APPROVED' || empty($cardPayment['id'])) return $this->review($payment);
            PublicPayment::whereKey($payment->id)->where('status','!=','received')->update(['provider_payment_id'=>$cardPayment['id']]);
            // Do not trust browser-supplied card type when deciding whether to collect a fee.
            $actualType = $cardPayment['card_details']['card']['card_type'] ?? 'UNKNOWN';
            if (! $this->matches($payment, $cardPayment)
                || SquareProcessingFee::fromConfiguration($payment->base_amount, $actualType, $payment->fee_rules) !== $payment->processing_fee_amount) {
                $cancel = $this->api($payment)->withBody('{}', 'application/json')->post($this->url($payment).'/'.rawurlencode($cardPayment['id']).'/cancel');
                return $cancel->successful() && $cancel->json('payment.status') === 'CANCELED'
                    ? $this->failed($payment, 'Your card needs a new fee review. No payment was collected; a temporary authorization may appear. Please start again.')
                    : $this->review($payment);
            }
            $response = $this->api($payment)->withBody('{}', 'application/json')->post($this->url($payment).'/'.rawurlencode($cardPayment['id']).'/complete');
            if (! $response->successful()) return $this->review($payment);
            return $this->reconcile($payment, $response->json('payment', []));
        } catch (\Throwable $exception) {
            report($exception);
            return $this->review($payment);
        }
    }

    public function reconcile(PublicPayment $payment, array $provider): PublicPayment
    {
        return DB::transaction(function () use ($payment, $provider) {
            $locked = PublicPayment::lockForUpdate()->findOrFail($payment->id);
            if ($locked->status === 'received') return $locked;
            if (! $this->matches($locked, $provider)) return $this->review($locked);
            $locked->update(['provider_payment_id'=>$provider['id']]);
            if (in_array($provider['status'] ?? '', ['CANCELED','FAILED'], true)) {
                return $this->failed($locked, 'This card payment did not go through. You can start a new payment.');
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
            if ($locked->status === 'received') return $locked;
            $locked->update(['status'=>'review_required', 'status_message'=>"We couldn't confirm your payment. Your card may have been charged - please check your card charges before trying again."]);
            AdminNotice::firstOrCreate(['public_payment_id'=>$locked->id, 'type'=>'public_payment_review'], [
                'title'=>'Public payment needs review', 'message'=>'Check Square before retrying or recording this payment. Payer: '.$locked->payer_name.'. Total: '.Money::format($locked->amount).'. Reference: '.$locked->uuid,
            ]);
            return $locked;
        }, 3);
    }

    private function failed(PublicPayment $payment, string $message): PublicPayment
    {
        PublicPayment::whereKey($payment->id)->where('status','!=','received')->update(['status'=>'failed', 'status_message'=>$message]);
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
        return $response->successful() ? $this->reconcile($payment,$response->json('payment',[])) : $this->review($payment);
    }
}
