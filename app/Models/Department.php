<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 部門主檔模型。
 */
class Department extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
    ];

    /**
     * 所屬部門的所有員工帳號。
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * 本部門提出的採購申請單。
     */
    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }
}
