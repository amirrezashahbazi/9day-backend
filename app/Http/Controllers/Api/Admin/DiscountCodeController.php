<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\DiscountType;
use App\Enums\InvoiceServiceType;
use App\Http\Controllers\Controller;
use App\Models\DiscountCode;
use App\Models\DiscountCodeUsage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DiscountCodeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'active' => ['nullable', 'boolean'],
        ]);

        $rows = DiscountCode::query()
            ->with('creator')
            ->when(filled($filters['q'] ?? null), function ($q) use ($filters) {
                $term = trim($filters['q']);
                $q->where(function ($inner) use ($term) {
                    $inner->where('code', 'ilike', "%{$term}%")
                        ->orWhere('title', 'ilike', "%{$term}%");
                });
            })
            ->when(array_key_exists('active', $filters) && $filters['active'] !== null, fn ($q) => $q->where('is_active', (bool) $filters['active']))
            ->latest('id')
            ->limit(200)
            ->get();

        return response()->json([
            'data' => $rows->map(fn (DiscountCode $row) => $this->payload($row))->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $row = DiscountCode::query()->create([
            ...$data,
            'code' => mb_strtoupper(trim($data['code'])),
            'created_by' => $request->user()?->id,
            'used_count' => 0,
        ]);

        return response()->json([
            'message' => 'کد تخفیف ثبت شد.',
            'discount' => $this->payload($row->load('creator')),
        ], 201);
    }

    public function update(Request $request, DiscountCode $discountCode): JsonResponse
    {
        $data = $this->validated($request, $discountCode->id);
        $discountCode->fill([
            ...$data,
            'code' => mb_strtoupper(trim($data['code'])),
        ])->save();

        return response()->json([
            'message' => 'کد تخفیف به‌روزرسانی شد.',
            'discount' => $this->payload($discountCode->fresh()->load('creator')),
        ]);
    }

    public function destroy(DiscountCode $discountCode): JsonResponse
    {
        $discountCode->delete();

        return response()->json(['message' => 'کد تخفیف حذف شد.']);
    }

    public function report(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'created_from' => ['nullable', 'date_format:Y-m-d'],
            'created_to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = DiscountCodeUsage::query()
            ->with(['discountCode.creator', 'user', 'appliedBy', 'invoice'])
            ->when(filled($filters['created_from'] ?? null), fn ($q) => $q->whereDate('created_at', '>=', $filters['created_from']))
            ->when(filled($filters['created_to'] ?? null), fn ($q) => $q->whereDate('created_at', '<=', $filters['created_to']))
            ->when(filled($filters['q'] ?? null), function ($q) use ($filters) {
                $term = trim($filters['q']);
                $q->where(function ($inner) use ($term) {
                    $inner->whereHas('discountCode', fn ($code) => $code->where('code', 'ilike', "%{$term}%")->orWhere('title', 'ilike', "%{$term}%"))
                        ->orWhereHas('user', function ($user) use ($term) {
                            $user->where('mobile', 'like', "%{$term}%")
                                ->orWhere('first_name', 'ilike', "%{$term}%")
                                ->orWhere('last_name', 'ilike', "%{$term}%");
                        });
                });
            })
            ->latest('id');

        $page = $query->paginate(min(100, max(1, (int) ($filters['per_page'] ?? 20))));

        return response()->json([
            'data' => $page->getCollection()->map(function (DiscountCodeUsage $usage) {
                return [
                    'id' => $usage->id,
                    'amount' => $usage->amount,
                    'created_at' => $usage->created_at?->toIso8601String(),
                    'code' => $usage->discountCode?->code,
                    'title' => $usage->discountCode?->title,
                    'created_by' => $usage->discountCode?->creator ? [
                        'id' => $usage->discountCode->creator->id,
                        'first_name' => $usage->discountCode->creator->first_name,
                        'last_name' => $usage->discountCode->creator->last_name,
                        'mobile' => $usage->discountCode->creator->mobile,
                    ] : null,
                    'used_for' => $usage->user ? [
                        'id' => $usage->user->id,
                        'first_name' => $usage->user->first_name,
                        'last_name' => $usage->user->last_name,
                        'mobile' => $usage->user->mobile,
                    ] : null,
                    'applied_by' => $usage->appliedBy ? [
                        'id' => $usage->appliedBy->id,
                        'first_name' => $usage->appliedBy->first_name,
                        'last_name' => $usage->appliedBy->last_name,
                    ] : null,
                    'invoice' => $usage->invoice ? [
                        'id' => $usage->invoice->id,
                        'number' => $usage->invoice->number,
                        'total' => $usage->invoice->total,
                        'status' => $usage->invoice->status?->value,
                    ] : null,
                ];
            })->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?int $ignoreId = null): array
    {
        $serviceValues = array_map(fn (InvoiceServiceType $t) => $t->value, InvoiceServiceType::cases());

        return $request->validate([
            'code' => [
                'required',
                'string',
                'max:40',
                'regex:/^[A-Za-z0-9_-]+$/',
                Rule::unique('discount_codes', 'code')->ignore($ignoreId)->whereNull('deleted_at'),
            ],
            'title' => ['required', 'string', 'max:160'],
            'type' => ['required', Rule::enum(DiscountType::class)],
            'value' => ['required', 'integer', 'min:1'],
            'max_uses' => ['nullable', 'integer', 'min:1'],
            'min_subtotal' => ['nullable', 'integer', 'min:0'],
            'valid_from' => ['nullable', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'is_active' => ['sometimes', 'boolean'],
            'applies_to' => ['nullable', 'array'],
            'applies_to.*' => ['string', Rule::in($serviceValues)],
            'allowed_mobile' => ['nullable', 'string', 'max:11'],
        ], [
            'code.required' => 'کد تخفیف را وارد کنید.',
            'code.unique' => 'این کد قبلاً ثبت شده است.',
            'title.required' => 'عنوان را وارد کنید.',
            'value.required' => 'مقدار تخفیف را وارد کنید.',
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(DiscountCode $row): array
    {
        return [
            'id' => $row->id,
            'code' => $row->code,
            'title' => $row->title,
            'type' => $row->type?->value,
            'value' => $row->value,
            'max_uses' => $row->max_uses,
            'used_count' => $row->used_count,
            'min_subtotal' => $row->min_subtotal,
            'valid_from' => $row->valid_from?->toIso8601String(),
            'valid_to' => $row->valid_to?->toIso8601String(),
            'is_active' => $row->is_active,
            'applies_to' => $row->applies_to,
            'allowed_mobile' => $row->allowed_mobile,
            'created_at' => $row->created_at?->toIso8601String(),
            'creator' => $row->relationLoaded('creator') && $row->creator ? [
                'id' => $row->creator->id,
                'first_name' => $row->creator->first_name,
                'last_name' => $row->creator->last_name,
            ] : null,
        ];
    }
}
