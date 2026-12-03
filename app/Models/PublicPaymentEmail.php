<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class PublicPaymentEmail extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array { return ['sent_at'=>'datetime']; }
    public function payment() { return $this->belongsTo(PublicPayment::class, 'public_payment_id'); }
}
