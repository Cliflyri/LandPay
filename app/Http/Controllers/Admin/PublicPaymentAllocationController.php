<?php
namespace App\Http\Controllers\Admin;

use App\Enums\OverpaymentDisposition;
use App\Http\Controllers\Controller;
use App\Models\{Client, PublicPayment};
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
        return view('admin.public-payments.apply', [
            'payment'=>$publicPayment, 'plan'=>$plan, 'client'=>Client::findOrFail($data['client_id']),
            'disposition'=>$data['overpayment_disposition'] ?? 'principal',
            'preview'=>app(PaymentService::class)->preview($plan, $publicPayment->base_amount, 'regular', $data['overpayment_disposition'] ?? 'principal'),
        ]);
    }

    public function store(Request $request, PublicPayment $publicPayment, PublicPaymentAllocationService $service)
    {
        $data = $this->data($request);
        $request->validate(['confirm'=>['accepted']]);
        $service->apply($publicPayment, (int)$data['plan'], (int)$data['client_id'],
            OverpaymentDisposition::from($data['overpayment_disposition'] ?? 'principal'), $request->user());
        return redirect()->route('admin.public-payments.show', $publicPayment)
            ->with('success', 'Payment applied to the plan. No new charge or notification was sent.');
    }

    private function data(Request $request): array
    {
        return $request->validate([
            'plan'=>['required', 'integer'], 'client_id'=>['required', 'integer'],
            'overpayment_disposition'=>['nullable', Rule::enum(OverpaymentDisposition::class)],
        ]);
    }
}
