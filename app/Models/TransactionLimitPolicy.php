<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class TransactionLimitPolicy extends Model
{
 protected $fillable=['transaction_type','provider_identifier','country_code','kyc_status','denomination','single_limit','daily_limit','monthly_limit','is_enabled','effective_from','effective_until'];
 protected function casts(): array{return ['single_limit'=>'integer','daily_limit'=>'integer','monthly_limit'=>'integer','is_enabled'=>'boolean','effective_from'=>'datetime','effective_until'=>'datetime'];}
}
