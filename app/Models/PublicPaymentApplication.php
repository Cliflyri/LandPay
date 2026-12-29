<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class PublicPaymentApplication extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
    protected function casts(): array
    {
        return ['amount'=>'integer', 'processing_fee_amount'=>'integer', 'applied_at'=>'datetime', 'canceled_at'=>'datetime'];
    }
    public function publicPayment() { return $this->belongsTo(PublicPayment::class); }
    public function payment() { return $this->belongsTo(Payment::class); }
    public function appliedBy() { return $this->belongsTo(User::class, 'applied_by_user_id'); }
    public function canceledBy() { return $this->belongsTo(User::class, 'canceled_by_user_id'); }
}
