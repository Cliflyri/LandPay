<?php
namespace App\Http\Controllers\Admin;

use App\Enums\OverpaymentDisposition;
use App\Http\Controllers\Controller;
use App\Models\{Client, PublicPayment, PublicPaymentApplication};
use App\Services\{PaymentService, PublicPaymentAllocationService};
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PublicPaymentAllocationController extends Controller
{
    public function create(Request $request, PublicPayment $publicPayment, PublicPaymentAllocationService $service)
    {
        $service->assertAvailable($publicPayment);
        if (!$request->filled('plan')) {
            $clients = Client::whereNull('archived_at')->whereHas('memberships', fn ($q) => $q
                ->whereNull('effective_to')->whereDate('effective_from', '<=', today())
                ->whereHas('paymentPlan', fn ($q) => $q->whereIn('status', ['active', 'paused'])))
                ->with('memberships.paymentPlan')->orderBy('last_name')->orderBy('first_name')->get();
            return view('admin.take-payment.select', [
                'clients'=>$clients, 'heading'=>'Apply public payment to a plan',
                'intro'=>'Find the client by name, email, or plan number. Clients and plans created after the payment are eligible.',
                'selectionUrl'=>route('admin.public-payments.apply.create', $publicPayment),
                'backUrl'=>route('admin.public-payments.show', $publicPayment),
            ]);
        }
        $data = $this->data($request);
        $plan = $service->plan((int)$data['plan'], (int)$data['client_id']);
        $amount = isset($data['amount']) ? \App\Support\Money::toCents($data['amount']) : $publicPayment->remainingAmount();
        if ($amount <= 0 || $amount > $publicPayment->remainingAmount()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['amount'=>'Enter an amount within the remaining unapplied balance.']);
        }
        return view('admin.public-payments.apply', [
            'amount'=>$amount, 'requestKey'=>(string) \Illuminate\Support\Str::uuid(),
            'payment'=>$publicPayment, 'plan'=>$plan, 'client'=>Client::findOrFail($data['client_id']),
            'disposition'=>$data['overpayment_disposition'] ?? 'principal',
            'preview'=>app(PaymentService::class)->preview($plan, $amount, 'regular', $data['overpayment_disposition'] ?? 'principal'),
        ]);
    }

    public function store(Request $request, PublicPayment $publicPayment, PublicPaymentAllocationService $service)
    {
        $data = $this->data($request);
        $request->validate(['confirm'=>['accepted'], 'amount'=>['required'], 'request_key'=>['required', 'uuid']]);
        $service->apply($publicPayment, (int)$data['plan'], (int)$data['client_id'],
            OverpaymentDisposition::from($data['overpayment_disposition'] ?? 'principal'), $request->user(), \App\Support\Money::toCents($data['amount']), $request->input('request_key'));
        return redirect()->route('admin.public-payments.show', $publicPayment)
            ->with('success', 'Payment applied to the plan. No new charge or notification was sent.');
    }

    public function cancel(Request $request, PublicPayment $publicPayment, PublicPaymentApplication $application, PublicPaymentAllocationService $service)
    {
        $data = $request->validate(['reason'=>['required', 'string', 'max:500'], 'confirm'=>['accepted']]);
        $service->cancel($publicPayment, $application, $request->user(), $data['reason']);
        return redirect()->route('admin.public-payments.show', $publicPayment)
            ->with('success', 'Allocation canceled. Its amount is available to apply again. The card charge and processing fee were not changed.');
    }

    private function data(Request $request): array
    {
        return $request->validate([
            'amount'=>['sometimes', 'required', 'regex:/^\d{1,10}(\.\d{1,2})?$/'],
            'plan'=>['required', 'integer'], 'client_id'=>['required', 'integer'],
            'overpayment_disposition'=>['nullable', Rule::enum(OverpaymentDisposition::class)],
        ]);
    }
}
