<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
class TransactionLimitReservation extends Model
{
 public const RESERVED='reserved',CONSUMED='consumed',RELEASED='released';
 protected $fillable=['user_id','transaction_type','provider_identifier','transaction_reference','country_code','kyc_status','denomination','amount','status','reserved_at','consumed_at','released_at','release_reason'];
 public function user(): BelongsTo { return $this->belongsTo(User::class, 'user_id', 'uuid'); }
 protected function casts(): array{return ['amount'=>'integer','reserved_at'=>'datetime','consumed_at'=>'datetime','released_at'=>'datetime'];}
}
