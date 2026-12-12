<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use App\Models\{AppSetting, PublicPayment, PublicPaymentEmail};
use App\Services\{PaymentMethodConfigurationService, PublicPaymentActionService, PublicPaymentEmailService, PublicPaymentService, PublicPaymentSettings};
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
class PublicPaymentController extends Controller
{
    public function settings(Request $request)
    {
        $data = $request->validate([
            'methods'=>['array'], 'methods.*'=>[Rule::in(PaymentMethodConfigurationService::METHODS)],
            'minimum'=>['nullable','regex:/^\d{1,10}(\.\d{1,2})?$/'], 'maximum'=>['nullable','regex:/^\d{1,10}(\.\d{1,2})?$/'],
            'confirmation'=>['required','string','max:1000'],
        ]);
        $min = filled($data['minimum'] ?? null) ? Money::toCents($data['minimum']) : null;
        $max = filled($data['maximum'] ?? null) ? Money::toCents($data['maximum']) : null;
        if ($max !== null && ($max < 1 || ($min !== null && $max < $min))) throw \Illuminate\Validation\ValidationException::withMessages(['maximum'=>'Maximum must be positive and at least the minimum.']);
        if ($request->boolean('admin_email') && ! filter_var(app(PublicPaymentSettings::class)->adminEmail(),FILTER_VALIDATE_EMAIL)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['admin_email'=>'Set a valid admin notification email address in notification settings first.']);
        }
        AppSetting::putMany([
            'public_payment_waive_fees'=>$request->boolean('waive_fees')?'1':'0',
            'public_payments_enabled'=>$request->boolean('enabled')?'1':'0',
            'public_payment_methods'=>implode(',',array_unique($data['methods'] ?? [])),
            'public_payment_admin_email'=>$request->boolean('admin_email')?'1':'0',
            'public_payment_minimum'=>$min === null ? '' : (string)$min,
            'public_payment_maximum'=>$max === null ? '' : (string)$max,
            'public_payment_confirmation'=>$data['confirmation'],
        ]);
        return redirect()->route('admin.payment-methods.index', ['tab'=>'public'])->with('success','Public payment settings saved.');
    }
    public function index()
    {
        return view('admin.public-payments.index',['payments'=>PublicPayment::latest()->paginate(30)]);
    }
    public function show(PublicPayment $publicPayment, PublicPaymentActionService $actions)
    {
        $availableAction = null; $squareStatus = null; $actionWarning = null;
        try {
            $provider = $actions->snapshot($publicPayment);
            $squareStatus = $provider['status'] ?? null;
            $availableAction = $actions->eligible($publicPayment,$provider);
        } catch (\Throwable $exception) {
            report($exception);
            $actionWarning = 'Square status is unavailable. Cancel and refund actions are hidden until it can be verified.';
        }
        return view('admin.public-payments.show',[
            'payment'=>$publicPayment->load('emails','actions','planPayment.financialTransaction.paymentPlan','appliedBy'), 'availableAction'=>$availableAction,
            'squareStatus'=>$squareStatus, 'actionWarning'=>$actionWarning,
            'paymentNotices'=>\App\Models\AdminNotice::where('public_payment_id', $publicPayment->id)
                ->whereNull('dismissed_at')->latest()->get(),
        ]);
    }
    public function action(Request $request, PublicPayment $publicPayment, string $action, PublicPaymentActionService $service)
    {
        abort_unless(in_array($action,['cancel','refund'],true),404);
        $data = $request->validate([
            'confirmation'=>['required',Rule::in([strtoupper($action)])],
            'reason'=>['required','string','max:192'],
        ]);
        try {
            $result = $service->execute($publicPayment,$action,$request->user(),$data['reason']);
        } catch (\Illuminate\Validation\ValidationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            report($exception);
            return back()->with('warning','Could not confirm the action. Refresh the payment details to check its recorded status before doing anything in Square.');
        }
        return redirect()->route('admin.public-payments.show',$publicPayment)->with(
            $result->status === 'completed' ? 'success' : 'warning',
            $result->result ?: 'The action is being checked. Refresh the payment details for its status.');
    }
    public function check(PublicPayment $publicPayment, PublicPaymentService $service)
    {
        if (! $publicPayment->provider_payment_id) return back()->with('warning','No Square payment ID is saved, so an automatic status check is unavailable. Check this reference in Square.');
        try {
            $payment = $service->check($publicPayment);
        } catch (\Throwable $exception) {
            report($exception);
            return back()->with('warning','Could not retrieve the payment from Square. Nothing was charged or canceled. Please try checking again.');
        }
        return back()->with($payment->status === 'received' ? 'success' : 'warning',
            $payment->status === 'received' ? 'Square confirms this payment is completed. LandPay has recorded it as received.'
                : ($payment->status_message ?: 'Square has not confirmed a completed payment. Nothing was charged or canceled by this check.'));
    }
    public function retry(PublicPayment $publicPayment, PublicPaymentEmail $email, PublicPaymentEmailService $service)
    {
        abort_unless($email->public_payment_id === $publicPayment->id && in_array($publicPayment->status,['received','refund_pending','refund_failed','refunded'],true),404);
        abort_unless(in_array($email->status,['pending','failed'],true),409);
        $email->update(['attempts'=>0]);
        $service->deliver($email);
        return back()->with('success','Email retry finished. See the delivery status below.');
    }
}
