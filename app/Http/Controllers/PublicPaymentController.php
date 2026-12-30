<?php
namespace App\Http\Controllers;
use App\Models\PublicPayment;
use App\Services\{PublicPaymentService, PublicPaymentSettings, SquareProcessingFee};
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Crypt};
use Illuminate\Support\Str;
use Illuminate\Validation\{Rule, ValidationException};

class PublicPaymentController extends Controller
{
    public function __construct(private PublicPaymentSettings $settings, private PublicPaymentService $payments) {}
    private function adminId(): ?int
    {
        return request()->routeIs('admin.take-payment.general.*') ? (int) request()->user()->id : null;
    }
    public function create(Request $request, \App\Services\PropertyReservationService $reservations)
    {
        $reservation = null;
        if ($this->adminId() === null && ($request->has('property_id') || $request->has('purchase_option'))) {
            try {
                $selection = $request->validate(['property_id'=>['required','integer','min:1'], 'purchase_option'=>['required',Rule::in(['cash','payments'])]]);
                $reservation = $reservations->details((int)$selection['property_id'], $selection['purchase_option']);
            } catch (ValidationException $e) {
                return response()->view('public-payments.reservation-unavailable', [], 422);
            }
        }
        $settings = $this->settings->values();
        $methods = $this->settings->methods();
        $private = (string) parse_url(config('app.url'), PHP_URL_HOST);
        foreach ($methods as &$method) {
            foreach (['instructions','recipient'] as $key) if ($private && $private !== config('public_payments.host')) {
                $method[$key] = str_ireplace($private, config('public_payments.host'), $method[$key]);
            }
            foreach (['link','image_url'] as $key) {
                if (! str_starts_with($method[$key], 'https://') || parse_url($method[$key],PHP_URL_HOST) === $private) $method[$key] = '';
            }
        }
        unset($method);
        $token = Crypt::encryptString(json_encode(['uuid'=>(string) Str::uuid(), 'expires'=>time()+86400, 'admin_user_id'=>$this->adminId(), 'reservation'=>$reservation]));
        $square = $this->settings->squareConfiguration();
        $adminPayment = $this->adminId() !== null;
        return response()->view($adminPayment ? 'admin.take-payment.general' : 'public-payments.form', compact('settings','methods','token','square','adminPayment','reservation'))
            ->header('Cache-Control', 'no-store, private');
    }
    private function token(string $value): array
    {
        try {
            $data = json_decode(Crypt::decryptString($value), true, flags: JSON_THROW_ON_ERROR);
            if (! Str::isUuid($data['uuid'] ?? '') || ($data['expires'] ?? 0) < time()) throw new \RuntimeException;
            if (($data['admin_user_id'] ?? null) !== $this->adminId()) throw new \RuntimeException;
            return $data;
        } catch (\Throwable) {
            throw ValidationException::withMessages(['payment'=>'This payment form has expired. Refresh the page to start again.']);
        }
    }
    private function available(): void
    {
        abort_unless($this->settings->values()['enabled'] && collect($this->settings->methods())->contains('key','card'), 422, 'Card payments are currently unavailable.');
    }
    public function quote(Request $request)
    {
        $this->available();
        $data = $request->validate([
            'token'=>['required','string','max:5000'], 'amount'=>['required','regex:/^\d{1,10}(\.\d{1,2})?$/'],
            'payer_name'=>['required','string','max:120'], 'payer_email'=>['required','email:rfc','max:254'],
            'purpose'=>['required','string','max:1000'], 'card_type'=>['required',Rule::in(['CREDIT','DEBIT','PREPAID','UNKNOWN'])],
            'website'=>['nullable','max:0'], 'waive_processing_fee'=>['sometimes','boolean'],
        ]);
        $token = $this->token($data['token']);
        $reservation = isset($token['reservation']) ? app(\App\Services\PropertyReservationService::class)->verify($token['reservation']) : null;
        $base = Money::toCents($data['amount']);
        if ($reservation && $base !== $reservation['amount']) {
            throw ValidationException::withMessages(['amount'=>'The reservation amount cannot be changed. Please reopen the property reservation.']);
        }
        if ($reservation) $data['purpose'] = app(\App\Services\PropertyReservationService::class)->purpose($reservation);
        $settings = $this->settings->values();
        if ($base < 1 || (filled($settings['minimum']) && $base < (int)$settings['minimum'])
            || (filled($settings['maximum']) && $base > (int)$settings['maximum'])) {
            throw ValidationException::withMessages(['amount'=>'Enter an amount within the payment limits shown.']);
        }
        $config = $this->settings->squareConfiguration();
        $waived = $this->adminId() !== null && $request->boolean('waive_processing_fee');
        $fee = $waived ? 0 : SquareProcessingFee::fromConfiguration($base,$data['card_type'],$config);
        $quote = [
            'uuid'=>$token['uuid'], 'expires'=>time()+600, 'admin_user_id'=>$this->adminId(), 'admin_fee_waived'=>$waived, 'base_amount'=>$base, 'processing_fee_amount'=>$fee, 'amount'=>$base+$fee,
            'payer_name'=>trim($data['payer_name']), 'payer_email'=>strtolower(trim($data['payer_email'])), 'purpose'=>trim($data['purpose']),
            'reservation'=>$reservation, 'card_type'=>$data['card_type'], 'fee_rules'=>$config, 'environment'=>$config['environment'], 'location_id'=>$config['location_id'],
        ];
        return response()->json(['quote'=>Crypt::encryptString(json_encode($quote)), 'base'=>$base, 'fee'=>$fee, 'total'=>$base+$fee]);
    }
    public function store(Request $request)
    {
        $data = $request->validate(['token'=>['required','string','max:5000'],'quote'=>['required','string','max:10000'],'source_id'=>['required','string','max:255']]);
        $token = $this->token($data['token']);
        if ($existing = PublicPayment::where('uuid',$token['uuid'])->first()) return $this->result($existing);
        $this->available();
        $quote = $this->token($data['quote']);
        abort_unless($quote['uuid'] === $token['uuid'], 422);
        if (($quote['reservation'] ?? null) !== ($token['reservation'] ?? null)) abort(422);
        if (!empty($quote['reservation'])) app(\App\Services\PropertyReservationService::class)->verify($quote['reservation']);
        $config = $this->settings->squareConfiguration();
        $settings = $this->settings->values();
        if ($quote['fee_rules'] !== $config
            || (filled($settings['minimum']) && $quote['base_amount'] < (int)$settings['minimum'])
            || (filled($settings['maximum']) && $quote['base_amount'] > (int)$settings['maximum'])) {
            throw ValidationException::withMessages(['payment'=>'Payment settings changed. Please review your payment again.']);
        }
        return $this->result($this->payments->submit($quote,$data['source_id']));
    }
    public function status(Request $request)
    {
        $data = $request->validate(['token'=>['required','string','max:5000']]);
        $token = $this->token($data['token']);
        $payment = PublicPayment::where('uuid',$token['uuid'])->first();
        return $payment ? $this->result($payment) : response()->json(['status'=>'new']);
    }
    private function result(PublicPayment $payment)
    {
        $message = $payment->status_message;
        if (str_starts_with($message ?? '', 'Square authorized this payment, but it has not been captured.')) {
            $message = 'Square authorized this payment, but it has not been captured. A pending hold may appear on your card, but will eventually expire. Please check your card before trying again.';
        }
        return response()->json([
            'status'=>$payment->status, 'reference'=>$payment->uuid, 'base'=>$payment->base_amount,
            'fee'=>$payment->processing_fee_amount, 'total'=>$payment->amount,
            'message'=>$payment->status === 'received' ? ($payment->reservation ? 'Thank you. Your payment was received. We will follow up with you to confirm the details.' : $this->settings->values()['confirmation'])
                : ($message ?: "We're waiting for payment confirmation. Please check your card charges before trying again."),
        ]);
    }
}
