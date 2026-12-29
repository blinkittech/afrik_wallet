<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
class DeveloperApp extends Model
{
    use SoftDeletes;

    public const STATUS_ACTIVE='active', STATUS_INACTIVE='inactive', STATUS_ARCHIVED='archived';
    protected $fillable=['developer_account_id','name','description','website_url','callback_url','status'];
    public function developerAccount(): BelongsTo { return $this->belongsTo(DeveloperAccount::class); }
    public function apiKeys(): HasMany { return $this->hasMany(DeveloperApiKey::class,'developer_app_id'); }
    public function webhooks(): HasMany { return $this->hasMany(DeveloperWebhook::class,'developer_app_id'); }
    public function isUsable(): bool { return $this->status===self::STATUS_ACTIVE; }
}
