<?php

namespace App\Services;

use App\Enums\DiscountType;
use App\Enums\InvoiceServiceType;
use App\Enums\InvoiceStatus;
use App\Models\AppSetting;
use App\Models\DiscountCode;
use App\Models\DiscountCodeUsage;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class InvoiceIssuer
{
    /**
     * @param  list<array{description: string, quantity?: int, unit_amount: int, meta?: array<string, mixed>}>  $lines
     */
    public function issue(
        User $account,
        InvoiceServiceType $serviceType,
        array $lines,
        ?User $actor = null,
        ?Model $related = null,
        ?string $discountCode = null,
        ?string $notes = null,
    ): Invoice {
        $normalized = [];
        foreach (array_values($lines) as $index => $line) {
            $qty = max(1, (int) ($line['quantity'] ?? 1));
            $unit = max(0, (int) $line['unit_amount']);
            $normalized[] = [
                'row_number' => $index + 1,
                'description' => trim((string) $line['description']),
                'quantity' => $qty,
                'unit_amount' => $unit,
                'line_total' => $qty * $unit,
                'meta' => $line['meta'] ?? null,
            ];
        }
        if ($normalized === []) {
            throw new InvalidArgumentException('فاکتور باید حداقل یک ردیف داشته باشد.');
        }

        $subtotal = array_sum(array_column($normalized, 'line_total'));
        $taxRaw = AppSetting::query()->where('key', 'invoice_tax_percent')->value('value');
        $taxPercent = $taxRaw === null ? 0 : max(0, min(100, (int) $taxRaw));

        return DB::transaction(function () use ($account, $serviceType, $normalized, $subtotal, $taxPercent, $actor, $related, $discountCode, $notes) {
            $discount = null;
            $discountAmount = 0;
            if (filled($discountCode)) {
                $discount = $this->resolveDiscount((string) $discountCode, $serviceType, $subtotal, $account);
                $discountAmount = $this->discountAmount($discount, $subtotal);
            }

            $taxable = max(0, $subtotal - $discountAmount);
            $taxAmount = (int) floor($taxable * $taxPercent / 100);
            $total = $taxable + $taxAmount;

            $invoice = Invoice::query()->create([
                'number' => $this->nextNumber(),
                'user_id' => $account->id,
                'status' => InvoiceStatus::Unpaid,
                'service_type' => $serviceType,
                'related_type' => $related ? $related->getMorphClass() : null,
                'related_id' => $related?->getKey(),
                'subtotal' => $subtotal,
                'discount_amount' => $discountAmount,
                'tax_percent' => $taxPercent,
                'tax_amount' => $taxAmount,
                'total' => $total,
                'discount_code_id' => $discount?->id,
                'issued_by' => $actor?->id,
                'notes' => $notes,
            ]);

            foreach ($normalized as $row) {
                InvoiceItem::query()->create([
                    'invoice_id' => $invoice->id,
                    ...$row,
                ]);
            }

            if ($discount) {
                DiscountCodeUsage::query()->create([
                    'discount_code_id' => $discount->id,
                    'invoice_id' => $invoice->id,
                    'user_id' => $account->id,
                    'applied_by' => $actor?->id,
                    'amount' => $discountAmount,
                ]);
                DiscountCode::query()->whereKey($discount->id)->increment('used_count');
            }

            return $invoice->load(['items', 'user', 'discountCode', 'issuer']);
        });
    }

    public function markPaid(
        Invoice $invoice,
        User $actor,
        string $transactionNumber,
        string $trackingNumber,
        int $posAmount,
        ?string $posTerminal = null,
        ?InvoiceStatus $fromPending = null,
    ): Invoice {
        if ($invoice->status === InvoiceStatus::Paid) {
            throw new InvalidArgumentException('این فاکتور قبلاً پرداخت شده است.');
        }
        if ($invoice->status === InvoiceStatus::Cancelled) {
            throw new InvalidArgumentException('فاکتور لغو‌شده قابل پرداخت نیست.');
        }

        $tx = trim($transactionNumber);
        $track = trim($trackingNumber);
        if ($tx === '' || $track === '') {
            throw new InvalidArgumentException('شماره تراکنش و شماره پیگیری پوز الزامی است.');
        }

        $invoice->forceFill([
            'status' => InvoiceStatus::Paid,
            'transaction_number' => $tx,
            'tracking_number' => $track,
            'pos_amount' => max(1, $posAmount),
            'pos_terminal' => $posTerminal ? trim($posTerminal) : $invoice->pos_terminal,
            'paid_at' => now(),
            'paid_by' => $actor->id,
        ])->save();

        return $invoice->fresh()->load(['items', 'user', 'discountCode', 'issuer', 'payer']);
    }

    public function markPending(Invoice $invoice): Invoice
    {
        if ($invoice->status !== InvoiceStatus::Unpaid) {
            throw new InvalidArgumentException('فقط فاکتور پرداخت‌نشده را می‌توان در انتظار پرداخت گذاشت.');
        }
        $invoice->forceFill(['status' => InvoiceStatus::PendingPayment])->save();

        return $invoice->fresh()->load(['items', 'user', 'discountCode', 'issuer']);
    }

    public function userHasBlockingInvoice(int $userId): bool
    {
        return Invoice::query()
            ->where('user_id', $userId)
            ->whereIn('status', [InvoiceStatus::Unpaid->value, InvoiceStatus::PendingPayment->value])
            ->exists();
    }

    private function resolveDiscount(string $code, InvoiceServiceType $serviceType, int $subtotal, User $account): DiscountCode
    {
        $discount = DiscountCode::query()
            ->whereRaw('upper(code) = ?', [mb_strtoupper(trim($code))])
            ->lockForUpdate()
            ->first();
        if (! $discount || ! $discount->is_active) {
            throw new InvalidArgumentException('کد تخفیف معتبر نیست.');
        }
        if ($discount->valid_from && now()->lt($discount->valid_from)) {
            throw new InvalidArgumentException('کد تخفیف هنوز فعال نشده است.');
        }
        if ($discount->valid_to && now()->gt($discount->valid_to)) {
            throw new InvalidArgumentException('کد تخفیف منقضی شده است.');
        }
        if ($discount->max_uses !== null && $discount->used_count >= $discount->max_uses) {
            throw new InvalidArgumentException('سقف استفاده از کد تخفیف پر شده است.');
        }
        if ($discount->min_subtotal !== null && $subtotal < $discount->min_subtotal) {
            throw new InvalidArgumentException('مبلغ فاکتور برای این کد تخفیف کافی نیست.');
        }

        if ($discount->allowed_mobile) {
            $allowed = preg_replace('/\D+/', '', (string) $discount->allowed_mobile);
            $actual = preg_replace('/\D+/', '', (string) $account->mobile);
            if ($allowed !== '' && $allowed !== $actual) {
                throw new InvalidArgumentException('این کد تخفیف برای این کاربر معتبر نیست.');
            }
        }
        $applies = $discount->applies_to;
        if (is_array($applies) && $applies !== [] && ! in_array($serviceType->value, $applies, true)) {
            throw new InvalidArgumentException('این کد تخفیف برای این نوع خدمت قابل استفاده نیست.');
        }

        return $discount;
    }

    private function discountAmount(DiscountCode $discount, int $subtotal): int
    {
        if ($discount->type === DiscountType::Percent) {
            $percent = max(0, min(100, $discount->value));

            return (int) floor($subtotal * $percent / 100);
        }

        return max(0, min($subtotal, $discount->value));
    }

    private function nextNumber(): string
    {
        // جلوگیری از شماره تکراری در صدور همزمان
        DB::select('select pg_advisory_xact_lock(?)', [870_120_007]);

        $latest = Invoice::query()
            ->orderByDesc('id')
            ->lockForUpdate()
            ->value('number');

        // شماره‌های قبلی ممکن است «9D-...» داشته باشند؛ فقط رقم‌ها را مبنا قرار می‌دهیم.
        $digits = is_string($latest) ? preg_replace('/\D+/', '', $latest) : '';
        $seq = $digits !== '' ? ((int) $digits) + 1 : 1;

        return (string) $seq;
    }
}
