<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class PublicPayment extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array
    {
        return ['reservation'=>'array', 'base_amount'=>'integer', 'processing_fee_amount'=>'integer', 'amount'=>'integer', 'fee_rules'=>'array', 'received_at'=>'datetime', 'applied_at'=>'datetime', 'plan_reversed_at'=>'datetime'];
    }
    public function applications() { return $this->hasMany(PublicPaymentApplication::class); }
    public function remainingAmount(): int
    {
        return max(0, $this->base_amount - (int) $this->applications()->whereNull('canceled_at')->sum('amount'));
    }
    public function planPayment() { return $this->belongsTo(Payment::class, 'payment_id'); }
    public function appliedBy() { return $this->belongsTo(User::class, 'applied_by_user_id'); }
    public function actions() { return $this->hasMany(PublicPaymentAction::class); }
    public function emails() { return $this->hasMany(PublicPaymentEmail::class); }
    public function getRouteKeyName(): string { return 'uuid'; }
}
