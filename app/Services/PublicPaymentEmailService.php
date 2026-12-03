<?php
namespace App\Services;
use App\Mail\PublicPaymentMail;
use App\Models\PublicPaymentEmail;
use Illuminate\Support\Facades\Mail;
class PublicPaymentEmailService
{
    public function deliver(PublicPaymentEmail $email): void
    {
        if (! PublicPaymentEmail::whereKey($email->id)->whereIn('status', ['pending', 'failed'])
            ->where('attempts', '<', 5)->update(['status'=>'sending', 'attempts'=>$email->attempts + 1])) return;
        try {
            Mail::to($email->recipient)->send(new PublicPaymentMail($email->payment, $email->audience));
            $email->update(['status'=>'sent', 'sent_at'=>now(), 'last_error'=>null]);
        } catch (\Throwable $exception) {
            report($exception);
            $email->update(['status'=>'failed', 'last_error'=>'Email delivery failed. Check mail settings and retry.']);
        }
    }
}
