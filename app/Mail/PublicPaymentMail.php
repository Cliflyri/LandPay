<?php
namespace App\Mail;
use App\Models\PublicPayment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\{Address, Content, Envelope, Headers};
class PublicPaymentMail extends Mailable
{
    public function __construct(public PublicPayment $payment, public string $audience) {}
    public function envelope(): Envelope
    {
        return new Envelope(from: new Address(config('mail.from.address'), 'MohaveDeals'),
            subject: $this->audience === 'refund_req' ? 'Your MohaveDeals refund request' : ($this->audience === 'refund' ? 'Your MohaveDeals refund confirmation' : ($this->audience === 'admin' ? 'Public payment received - '.\App\Support\Money::format($this->payment->amount) : 'Your MohaveDeals payment confirmation')));
    }
    public function content(): Content { return new Content(view: $this->audience === 'payer' ? 'emails.public-payment-receipt' : 'emails.public-payment'); }
    public function headers(): Headers { return new Headers(messageId: $this->payment->uuid.'.'.$this->audience.'@'.config('public_payments.host')); }
}
