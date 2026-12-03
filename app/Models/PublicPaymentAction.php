<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class PublicPaymentAction extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array { return ['amount'=>'integer','request_payload'=>'array','completed_at'=>'datetime']; }
    public function payment() { return $this->belongsTo(PublicPayment::class, 'public_payment_id'); }
}
