<?php

namespace App\Http\Controllers\Admin;

use App\Services\MonthlyServiceFeeHistoryService;
use App\Enums\OverpaymentDisposition;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\ClientPaymentIntent;
use App\Models\Invoice;
use App\Models\PaymentPlan;
use App\Services\PaymentReceiptService;
use App\Services\FinancialBalanceService;
use App\Services\PaymentService;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PaymentController extends Controller
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly PaymentReceiptService $receipts,
        private readonly FinancialBalanceService $balances,
        private readonly MonthlyServiceFeeHistoryService $monthlyServiceFeeHistory,
    ) {}

    public function intentPreview(ClientPaymentIntent $intent): View
    {
        abort_unless($intent->status === 'announced', 409);
        $plan = $intent->paymentPlan()->firstOrFail();
        $data = [
            'client_payment_intent_id' => $intent->id,
            'received_date' => now()->toDateString(),
            'amount' => number_format($intent->amount / 100, 2, '.', ''),
            'payment_type' => 'regular',
            'payment_method' => $intent->method,
            'payer_client_id' => $intent->client_id,
            'external_reference' => $intent->client_reference,
            'overpayment_disposition' => $intent->overpayment_disposition,
            'client_note' => $intent->client_note,
            'invoice_id' => $intent->invoice_id,
            'invoice_label' => $intent->invoice?->invoice_number,
            'idempotency_token' => (string) Str::uuid(),
        ];
        $preview = $this->payments->preview($plan, $intent->amount, 'regular', $intent->overpayment_disposition, invoiceId: $intent->invoice_id);

        return $this->form($plan, $preview, $data);
    }

    public function create(PaymentPlan $plan): View
    {
        return $this->form($plan, null, request()->only(['received_date','client_payment_intent_id','amount','payment_method','payer_client_id','external_reference','overpayment_disposition','client_note','invoice_id','invoice_label']));
    }

    public function preview(Request $request, PaymentPlan $plan): View
    {
        $data = $this->validatePayment($request, $plan, false);
        $preview = $this->payments->preview(
            $plan,
            Money::toCents($data['amount']),
            $data['payment_type'],
            $data['overpayment_disposition'] ?? null,
            Money::toCents($data['service_fee_amount'] ?? '0'),
            \Illuminate\Support\Carbon::parse($data['received_date'])->startOfMonth()->toDateString(),
            invoiceId: isset($data['invoice_id']) ? (int) $data['invoice_id'] : null,
        );

        return $this->form($plan, $preview, $data);
    }

    public function store(Request $request, PaymentPlan $plan): RedirectResponse
    {
        $data = $this->validatePayment($request, $plan, true);
        $post = fn (): Payment => $this->payments->post(
            $plan,
            $request->user(),
            Money::toCents($data['amount']),
            $data['payment_type'],
            PaymentMethod::from($data['payment_method']),
            $data['received_date'],
            isset($data['payer_client_id']) ? (int) $data['payer_client_id'] : null,
            $data['external_reference'] ?? null,
            isset($data['overpayment_disposition']) ? OverpaymentDisposition::from($data['overpayment_disposition']) : null,
            'payment:'.$data['idempotency_token'],
            Money::toCents($data['service_fee_amount'] ?? '0'),
            \Illuminate\Support\Carbon::parse($data['received_date'])->startOfMonth()->toDateString(),
            invoiceId: isset($data['invoice_id']) ? (int) $data['invoice_id'] : null,
        );
        $payment = isset($data['client_payment_intent_id'])
            ? DB::transaction(function () use ($data, $plan, $request, $post): Payment {
                $intent = ClientPaymentIntent::query()->lockForUpdate()->findOrFail((int) $data['client_payment_intent_id']);
                abort_unless($intent->payment_plan_id === $plan->id && $intent->status === 'announced', 409);
                abort_unless((int) ($data['invoice_id'] ?? 0) === (int) ($intent->invoice_id ?? 0), 409);
                $payment = $post();
                $intent->update(['status' => 'received', 'payment_id' => $payment->id, 'received_at' => now()]);
                \App\Models\AdminNotice::query()
                    ->where('client_payment_intent_id', $intent->id)
                    ->whereNull('dismissed_at')
                    ->update(['dismissed_at' => now(), 'dismissed_by_user_id' => $request->user()->id]);

                return $payment;
            })
            : $post();

        $message = 'Payment posted successfully.';
        if ($request->boolean('email_receipt')) {
            $delivery = $this->receipts->send($payment, $request->user());
            $message .= ' Receipt emailed to '.$delivery->recipient_email.'.';
        }
        return redirect()->route('admin.payments.show', $payment)->with('success', $message);
    }

    public function payInvoiceInFull(Request $request, Invoice $invoice): RedirectResponse
    {
        $data = $request->validate([
            'received_date' => ['required', 'date'],
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
            'external_reference' => ['nullable', 'string', 'max:150'],
            'idempotency_token' => ['required', 'uuid'],
            'return_to' => ['required', Rule::in(['dashboard', 'plan', 'invoice'])],
        ]);
        $payment = $this->payments->postInvoiceInFull($invoice, $request->user(), PaymentMethod::from($data['payment_method']), $data['received_date'], $data['external_reference'] ?? null, 'invoice-full-payment:'.$data['idempotency_token']);
        $redirect = match ($data['return_to']) {
            'dashboard' => redirect()->route('admin.dashboard'),
            'plan' => redirect()->route('admin.plans.show', $invoice->payment_plan_id),
            default => redirect()->route('admin.invoices.show', $invoice),
        };
        return $redirect->with('success', 'Invoice '.$invoice->invoice_number.' paid in full for '.Money::format($payment->gross_amount).'.');
    }
    public function satisfyServiceFee(Request $request, PaymentPlan $plan): RedirectResponse
    {
        $data = $request->validate([
            'billing_month' => ['required', 'date_format:Y-m'],
            'note' => ['required', 'string', 'max:500'],
        ]);
        $month = \Illuminate\Support\Carbon::createFromFormat('Y-m', $data['billing_month'])->startOfMonth();

        DB::table('monthly_service_fee_satisfactions')->updateOrInsert(
            ['payment_plan_id' => $plan->id, 'billing_month' => $month->toDateString()],
            [
                'note' => trim($data['note']),
                'created_by_user_id' => $request->user()->id,
                'created_at' => now(),
                'updated_at' => now(),
                'revoked_by_user_id' => null,
                'revoked_at' => null,
            ]
        );

        return redirect()->route('admin.plans.payments.create', [$plan, 'received_date' => $month->toDateString()])
            ->with('success', 'Monthly service fee marked satisfied without payment.');
    }

    public function revokeServiceFeeSatisfaction(Request $request, PaymentPlan $plan, int $satisfaction): RedirectResponse
    {
        $record = DB::table('monthly_service_fee_satisfactions')
            ->where('id', $satisfaction)
            ->where('payment_plan_id', $plan->id)
            ->whereNull('revoked_at')
            ->first();
        abort_unless($record, 404);

        DB::table('monthly_service_fee_satisfactions')->where('id', $record->id)->update([
            'revoked_by_user_id' => $request->user()->id,
            'revoked_at' => now(),
            'updated_at' => now(),
        ]);

        return redirect()->route('admin.plans.payments.create', [$plan, 'received_date' => $record->billing_month])
            ->with('success', 'Monthly service-fee satisfaction reversed.');
    }

    public function update(Request $request, Payment $payment): RedirectResponse
    {
        $data = $request->validate([
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
            'external_reference' => ['nullable', 'string', 'max:150'],
            'correction_reason' => ['nullable', 'string', 'max:500'],
        ]);
        DB::transaction(function () use ($request, $payment, $data): void {
            // Serialize against payment cancellation, which locks this transaction.
            $transaction = \App\Models\FinancialTransaction::query()->lockForUpdate()->findOrFail($payment->financial_transaction_id);
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            if (\App\Models\FinancialTransaction::query()->where('reversal_of_transaction_id', $transaction->id)->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['payment' => 'Canceled payments cannot be edited.']);
            }
            if ($locked->publicPayment()->exists() || in_array($locked->clientPaymentIntent?->provider, ['square', 'stripe'], true)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['payment' => 'Processor-recorded payment details cannot be edited.']);
            }
            $before = ['payment_method' => $locked->payment_method->value, 'external_reference' => $locked->external_reference];
            $after = ['payment_method' => $data['payment_method'], 'external_reference' => filled($data['external_reference'] ?? null) ? trim($data['external_reference']) : null];
            if ($before === $after) return;
            // Deliberate metadata-only exception; retain the model's append-only guard.
            DB::table('payments')->where('id', $locked->id)->update($after);
            \App\Models\AuditLog::query()->create([
                'actor_type' => 'administrator', 'actor_user_id' => $request->user()->id,
                'event' => 'payment.details_corrected', 'auditable_type' => Payment::class, 'auditable_id' => $locked->id,
                'before_values' => $before, 'after_values' => $after + ['reason' => filled($data['correction_reason'] ?? null) ? trim($data['correction_reason']) : null],
                'ip_address' => $request->ip(), 'user_agent' => str($request->userAgent())->limit(500),
            ]);
        }, 3);
        return redirect()->route('admin.payments.show', $payment)->with('success', 'Payment details updated.');
    }

    public function show(Payment $payment): View
    {
        $payment->load(['financialTransaction.paymentPlan.memberships.client', 'financialTransaction.effects', 'allocations.invoice.items', 'allocations.invoiceItem', 'payer', 'emailDeliveries', 'clientPaymentIntent', 'publicPayment']);
        $reversal = $payment->financialTransaction->reversedBy()->first();

        $invoiceDetails = [];
        foreach ($payment->allocations->pluck('invoice')->filter()->unique('id') as $invoice) {
            $paid = (int) DB::table('payment_allocations')
                ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
                ->join('financial_transactions', 'financial_transactions.id', '=', 'payments.financial_transaction_id')
                ->where('payment_allocations.invoice_id', $invoice->id)
                ->whereNotExists(fn ($query) => $query->selectRaw('1')
                    ->from('financial_transactions as reversals')
                    ->whereColumn('reversals.reversal_of_transaction_id', 'financial_transactions.id'))
                ->sum('payment_allocations.amount');
            $invoiceDetails[$invoice->id] = [
                'paid' => $paid,
                'balance' => $this->balances->invoiceBalance($invoice),
            ];
        }

        return view('admin.payments.show', compact('payment', 'reversal', 'invoiceDetails'));
    }

    public function reverse(Request $request, Payment $payment): RedirectResponse
    {
        if ($payment->publicPayment()->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['payment'=>'Refund this payment from its public payment details. The plan will be reversed when Square accepts the refund request.']);
        }
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $hadReceipt = $payment->emailDeliveries()->where('template_slug', 'payment-receipt')->where('status', 'sent')->exists();
        $this->payments->reverse($payment, $request->user(), $data['reason']);
        if ($hadReceipt) {
            $this->receipts->send($payment->fresh(), $request->user(), true);
        }

        return redirect()->route('admin.payments.show', $payment)->with('success', 'Payment canceled successfully. Its financial effects were reversed and the original record was preserved.');
    }

    /** @param array<string, mixed>|null $preview @param array<string, mixed> $input */
    private function form(PaymentPlan $plan, ?array $preview = null, array $input = []): View
    {
        $plan->load(['memberships' => fn ($query) => $query->whereNull('effective_to')->with('client')]);
        $primaryClient = $plan->memberships->firstWhere('role', 'primary')?->client;
        $primaryClientName = $primaryClient?->organization_name
            ?: trim(collect([$primaryClient?->first_name, $primaryClient?->middle_name, $primaryClient?->last_name])->filter()->join(' '))
            ?: 'No primary client';

        $invoiceBalance = $plan->invoices()->get()->sum(fn ($invoice) => max(0, $this->balances->invoiceBalance($invoice)));
        $uninvoicedFirstPaymentDue = $this->payments->uninvoicedDueFirstPaymentAmount($plan);

        $selectedDate = \Illuminate\Support\Carbon::parse(
            $input['received_date'] ?? now()->toDateString()
        );

        $monthlyServiceFeeSummary = $this->monthlyServiceFeeHistory
            ->summaryForMonth($plan, $selectedDate);

        $scheduledFeeDate = $monthlyServiceFeeSummary['hasAssessment']
            ? null
            : app(\App\Services\AutomaticInvoiceService::class)->nextDate($plan, $selectedDate->copy()->startOfMonth());
        $monthlyServiceFeeSummary['scheduledDate'] = $scheduledFeeDate?->isSameMonth($selectedDate)
            ? $scheduledFeeDate->format('n/j/y')
            : null;

        return view('admin.payments.create', [
            'plan' => $plan,
            'primaryClientName' => $primaryClientName,
            'preview' => $preview,
            'input' => $input,
            'monthlyServiceFeeSummary' => $monthlyServiceFeeSummary,
            'defaultServiceFee' => '0.00',
            'contractBalance' => $this->balances->contractBalance($plan),
            'invoiceBalance' => $invoiceBalance,
            'uninvoicedFirstPaymentDue' => $uninvoicedFirstPaymentDue,
            'currentlyPayable' => $invoiceBalance + $uninvoicedFirstPaymentDue,
            'methods' => PaymentMethod::cases(),
            'idempotencyToken' => $input['idempotency_token'] ?? (string) Str::uuid(),
        ]);
    }

    /** @return array<string, mixed> */
    private function validatePayment(Request $request, PaymentPlan $plan, bool $posting): array
    {
        return $request->validate([
            'received_date' => ['required', 'date'],
            'amount' => ['required', 'decimal:0,2', 'gt:0'],
            'service_fee_amount' => ['nullable', 'decimal:0,2', 'min:0', 'lte:amount', Rule::when($request->input('payment_type') === 'principal_only', ['max:0'])],
            'payment_type' => ['required', Rule::in(['regular', 'principal_only', 'principal_with_service_fee'])],
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
            'email_receipt' => ['nullable', 'boolean'],
            'payer_client_id' => ['nullable', 'integer', Rule::exists('payment_plan_clients', 'client_id')->where(fn ($query) => $query->where('payment_plan_id', $plan->id)->whereNull('effective_to'))],
            'external_reference' => ['nullable', 'string', 'max:150'],
            'overpayment_disposition' => [$posting ? 'nullable' : 'nullable', Rule::enum(OverpaymentDisposition::class)],
            'idempotency_token' => ['required', 'uuid'],
            'invoice_id' => ['nullable', 'integer', Rule::exists('invoices', 'id')->where(fn ($query) => $query->where('payment_plan_id', $plan->id))],
            'client_payment_intent_id' => ['nullable', 'integer', 'exists:client_payment_intents,id'],
            'client_note' => ['nullable', 'string', 'max:1000'],
        ]);
    }
}
