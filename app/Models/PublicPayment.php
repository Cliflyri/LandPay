<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class PublicPayment extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array
    {
        return ['base_amount'=>'integer', 'processing_fee_amount'=>'integer', 'amount'=>'integer', 'fee_rules'=>'array', 'received_at'=>'datetime'];
    }
    public function actions() { return $this->hasMany(PublicPaymentAction::class); }
    public function emails() { return $this->hasMany(PublicPaymentEmail::class); }
    public function getRouteKeyName(): string { return 'uuid'; }
}
