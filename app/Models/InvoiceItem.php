<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceItem extends Model
{
    protected $fillable = [
        'invoice_id',
        'row_number',
        'description',
        'quantity',
        'unit_amount',
        'line_total',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'row_number' => 'integer',
            'quantity' => 'integer',
            'unit_amount' => 'integer',
            'line_total' => 'integer',
            'meta' => 'array',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
