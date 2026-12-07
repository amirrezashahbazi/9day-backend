<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Invoice */
class InvoiceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'status' => $this->status?->value,
            'service_type' => $this->service_type?->value,
            'service_label' => $this->service_type?->label(),
            'subtotal' => $this->subtotal,
            'discount_amount' => $this->discount_amount,
            'tax_percent' => $this->tax_percent,
            'tax_amount' => $this->tax_amount,
            'total' => $this->total,
            'pos_amount' => $this->pos_amount,
            'is_free' => $this->status?->value === 'paid'
                && (
                    (int) $this->pos_amount === 0
                    || str_contains((string) ($this->notes ?? ''), 'ثبت‌نام رایگان')
                ),
            'pos_terminal' => $this->pos_terminal,
            'transaction_number' => $this->transaction_number,
            'tracking_number' => $this->tracking_number,
            'paid_at' => $this->paid_at?->toIso8601String(),
            'notes' => $this->notes,
            'created_at' => $this->created_at?->toIso8601String(),
            'user' => $this->whenLoaded('user', fn () => [
                'id' => $this->user?->id,
                'first_name' => $this->user?->first_name,
                'last_name' => $this->user?->last_name,
                'mobile' => $this->user?->mobile,
                'national_code' => $this->user?->national_code,
            ]),
            'discount_code' => $this->whenLoaded('discountCode', fn () => $this->discountCode ? [
                'id' => $this->discountCode->id,
                'code' => $this->discountCode->code,
                'title' => $this->discountCode->title,
                'created_at' => $this->discountCode->created_at?->toIso8601String(),
                'created_by' => ($this->discountCode->relationLoaded('creator') && $this->discountCode->creator)
                    ? [
                        'id' => $this->discountCode->creator->id,
                        'first_name' => $this->discountCode->creator->first_name,
                        'last_name' => $this->discountCode->creator->last_name,
                    ]
                    : null,
            ] : null),
            'issuer' => $this->whenLoaded('issuer', fn () => $this->person($this->issuer)),
            'payer' => $this->whenLoaded('payer', fn () => $this->person($this->payer)),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'row_number' => $item->row_number,
                'description' => $item->description,
                'quantity' => $item->quantity,
                'unit_amount' => $item->unit_amount,
                'line_total' => $item->line_total,
                'meta' => $item->meta,
            ])->values()),
        ];
    }

    /** @return array{id: int, first_name: ?string, last_name: ?string, mobile: ?string}|null */
    private function person($user): ?array
    {
        if (! $user) {
            return null;
        }

        return [
            'id' => $user->id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'mobile' => $user->mobile,
        ];
    }
}
