<?php

namespace App\Models;

use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 核決權限規則表模型。
 */
class ApprovalRule extends Model
{
    use HasFactory;

    protected $fillable = [
        'step_order',
        'approver_role',
        'min_amount',
        'is_active',
        'updated_by',
    ];

    /**
     * 屬性型別轉換。
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'step_order' => 'integer',
            'approver_role' => UserRole::class,
            'min_amount' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    /**
     * 最後修改人。
     */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * 取得啟用中並依簽核順序排序的規則。
     */
    public function scopeActiveOrdered(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('step_order');
    }
}
