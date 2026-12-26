<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class SaleCompletionDecision extends Model
{
    protected $guarded=['id'];
    protected function casts(): array { return ['completion_date'=>'date']; }
    public function administrator() { return $this->belongsTo(User::class,'updated_by'); }
}
