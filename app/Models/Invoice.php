<?php

namespace App\Models;

use App\Enums\InvoiceServiceType;
use App\Enums\InvoiceStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Invoice extends Model
{
    protected $fillable = [
        'number',
        'user_id',
        'status',
        'service_type',
        'related_type',
        'related_id',
        'subtotal',
        'discount_amount',
        'tax_percent',
        'tax_amount',
        'total',
        'pos_amount',
        'discount_code_id',
        'pos_terminal',
        'transaction_number',
        'tracking_number',
        'paid_at',
        'paid_by',
        'issued_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'status' => InvoiceStatus::class,
            'service_type' => InvoiceServiceType::class,
            'subtotal' => 'integer',
            'discount_amount' => 'integer',
            'tax_percent' => 'integer',
            'tax_amount' => 'integer',
            'total' => 'integer',
            'pos_amount' => 'integer',
            'paid_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class)->orderBy('row_number');
    }

    public function discountCode(): BelongsTo
    {
        return $this->belongsTo(DiscountCode::class);
    }

    public function discountUsage(): HasOne
    {
        return $this->hasOne(DiscountCodeUsage::class);
    }

    public function related(): MorphTo
    {
        return $this->morphTo();
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function isOpen(): bool
    {
        return $this->status->blocksGate();
    }
}
