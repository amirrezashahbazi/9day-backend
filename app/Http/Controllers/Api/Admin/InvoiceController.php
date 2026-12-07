<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceServiceType;
use App\Http\Controllers\Controller;
use App\Http\Resources\InvoiceResource;
use App\Models\Course;
use App\Models\Invoice;
use App\Models\Lane;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\InvoiceIssuer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class InvoiceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'status' => ['nullable', Rule::enum(InvoiceStatus::class)],
            'service_type' => ['nullable', 'string', 'max:40'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'created_from' => ['nullable', 'date_format:Y-m-d'],
            'created_to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Invoice::query()
            ->with(['user', 'discountCode', 'issuer', 'payer', 'items'])
            ->when(filled($filters['status'] ?? null), fn ($q) => $q->where('status', $filters['status']))
            ->when(filled($filters['service_type'] ?? null), fn ($q) => $q->where('service_type', $filters['service_type']))
            ->when(filled($filters['user_id'] ?? null), fn ($q) => $q->where('user_id', $filters['user_id']))
            ->when(filled($filters['created_from'] ?? null), fn ($q) => $q->whereDate('created_at', '>=', $filters['created_from']))
            ->when(filled($filters['created_to'] ?? null), fn ($q) => $q->whereDate('created_at', '<=', $filters['created_to']))
            ->when(filled($filters['q'] ?? null), function ($q) use ($filters) {
                $term = trim($filters['q']);
                $q->where(function ($inner) use ($term) {
                    $inner->where('number', 'ilike', "%{$term}%")
                        ->orWhere('transaction_number', 'ilike', "%{$term}%")
                        ->orWhere('tracking_number', 'ilike', "%{$term}%")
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
            'data' => InvoiceResource::collection($page->getCollection())->resolve(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function show(Invoice $invoice): JsonResponse
    {
        $invoice->load(['user', 'discountCode', 'issuer', 'payer', 'items']);

        return response()->json(['invoice' => new InvoiceResource($invoice)]);
    }

    public function markPending(Invoice $invoice, InvoiceIssuer $issuer): JsonResponse
    {
        try {
            $updated = $issuer->markPending($invoice);
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'message' => 'وضعیت فاکتور به «در انتظار پرداخت» تغییر کرد.',
            'invoice' => new InvoiceResource($updated),
        ]);
    }

    public function markPaid(Request $request, Invoice $invoice, InvoiceIssuer $issuer): JsonResponse
    {
        $data = $request->validate([
            'transaction_number' => ['required', 'string', 'max:80'],
            'tracking_number' => ['required', 'string', 'max:80'],
            'pos_amount' => ['required', 'integer', 'min:1'],
            'pos_terminal' => ['nullable', 'string', 'max:80'],
        ], [
            'transaction_number.required' => 'شماره تراکنش پوز را وارد کنید.',
            'tracking_number.required' => 'شماره پیگیری پوز را وارد کنید.',
            'pos_amount.required' => 'مبلغ پرداختی پوز را وارد کنید.',
        ]);

        try {
            $updated = $issuer->markPaid(
                $invoice,
                $request->user(),
                $data['transaction_number'],
                $data['tracking_number'],
                (int) $data['pos_amount'],
                $data['pos_terminal'] ?? null,
            );
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'message' => 'پرداخت فاکتور ثبت شد.',
            'invoice' => new InvoiceResource($updated),
        ]);
    }

    public function catalog(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'type' => ['required', Rule::in(['course', 'lane', 'time_slot'])],
            'q' => ['nullable', 'string', 'max:80'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $term = trim((string) ($filters['q'] ?? ''));
        $limit = (int) ($filters['per_page'] ?? 30);

        $data = match ($filters['type']) {
            'lane' => $this->laneCatalog($term, $limit),
            'time_slot' => $this->timeSlotCatalog($term, $limit),
            default => $this->courseCatalog($term, $limit),
        };

        return response()->json(['data' => $data]);
    }

    public function storeManual(Request $request, InvoiceIssuer $issuer): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'mobile' => ['nullable', 'string', 'regex:/^09[0-9]{9}$/', 'required_without:user_id'],
            'service_type' => ['required', Rule::enum(InvoiceServiceType::class)],
            'discount_code' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'tax_percent' => ['nullable', 'integer', 'min:0', 'max:100'],
            // backward compatible single-line payload
            'amount' => ['nullable', 'integer', 'min:1'],
            'quantity' => ['nullable', 'integer', 'min:1'],
            'description' => ['nullable', 'string', 'max:255'],
            'items' => ['nullable', 'array', 'min:1'],
            'items.*.description' => ['required_with:items', 'string', 'max:255'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1'],
            'items.*.unit_amount' => ['required_with:items', 'integer', 'min:0'],
            'items.*.discount_amount' => ['nullable', 'integer', 'min:0'],
            'items.*.tax_percent' => ['nullable', 'integer', 'min:0', 'max:100'],
            'items.*.course_id' => ['nullable', 'integer', 'exists:courses,id'],
            'items.*.lane_id' => ['nullable', 'integer', 'exists:lanes,id'],
            'items.*.time_slot_id' => ['nullable', 'integer', 'exists:time_slots,id'],
            'items.*.schedule_ids' => ['nullable', 'array'],
            'items.*.schedule_ids.*' => ['integer'],
            'items.*.schedule_label' => ['nullable', 'string', 'max:255'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
        ], [
            'mobile.regex' => 'موبایل باید ۱۱ رقم و با ۰۹ شروع شود.',
            'mobile.required_without' => 'طرف حساب را انتخاب کنید.',
        ]);

        $user = null;
        if (! empty($data['user_id'])) {
            $user = User::query()->find($data['user_id']);
        } elseif (! empty($data['mobile'])) {
            $user = User::query()->where('mobile', $data['mobile'])->first();
        }
        if (! $user) {
            return response()->json(['message' => 'کاربر (طرف حساب) پیدا نشد.'], 404);
        }

        $serviceType = InvoiceServiceType::from($data['service_type']);
        $lines = [];

        if (! empty($data['items']) && is_array($data['items'])) {
            foreach ($data['items'] as $item) {
                $lines[] = [
                    'description' => $item['description'],
                    'quantity' => (int) ($item['quantity'] ?? 1),
                    'unit_amount' => (int) $item['unit_amount'],
                    'discount_amount' => (int) ($item['discount_amount'] ?? 0),
                    'tax_percent' => array_key_exists('tax_percent', $item) ? $item['tax_percent'] : null,
                    'meta' => [
                        'manual' => true,
                        'course_id' => $item['course_id'] ?? null,
                        'lane_id' => $item['lane_id'] ?? null,
                        'time_slot_id' => $item['time_slot_id'] ?? null,
                        'schedule_ids' => $item['schedule_ids'] ?? null,
                        'schedule_label' => $item['schedule_label'] ?? null,
                        'notes' => $item['notes'] ?? null,
                    ],
                ];
            }
        } else {
            if (empty($data['amount'])) {
                return response()->json(['message' => 'حداقل یک ردیف یا مبلغ وارد کنید.'], 422);
            }
            $lines[] = [
                'description' => $data['description'] ?: $serviceType->label(),
                'quantity' => (int) ($data['quantity'] ?? 1),
                'unit_amount' => (int) $data['amount'],
                'meta' => ['manual' => true],
            ];
        }

        try {
            $invoice = $issuer->issue(
                $user,
                $serviceType,
                $lines,
                $request->user(),
                null,
                $data['discount_code'] ?? null,
                $data['notes'] ?? null,
                array_key_exists('tax_percent', $data) ? (int) $data['tax_percent'] : null,
            );
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'message' => 'فاکتور دستی ثبت شد و پرداخت‌نشده صادر گردید.',
            'invoice' => new InvoiceResource($invoice->load(['user', 'items', 'discountCode', 'issuer', 'payer'])),
        ], 201);
    }

    public function courseFinance(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'status' => ['nullable', Rule::enum(InvoiceStatus::class)],
            'created_from' => ['nullable', 'date_format:Y-m-d'],
            'created_to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Invoice::query()
            ->with(['user', 'discountCode', 'items'])
            ->whereIn('service_type', ['course_enroll', 'course_renew'])
            ->when(filled($filters['status'] ?? null), fn ($q) => $q->where('status', $filters['status']))
            ->when(filled($filters['created_from'] ?? null), fn ($q) => $q->whereDate('created_at', '>=', $filters['created_from']))
            ->when(filled($filters['created_to'] ?? null), fn ($q) => $q->whereDate('created_at', '<=', $filters['created_to']))
            ->when(filled($filters['q'] ?? null), function ($q) use ($filters) {
                $term = trim($filters['q']);
                $q->where(function ($inner) use ($term) {
                    $inner->where('number', 'ilike', "%{$term}%")
                        ->orWhereHas('user', function ($user) use ($term) {
                            $user->where('mobile', 'like', "%{$term}%")
                                ->orWhere('first_name', 'ilike', "%{$term}%")
                                ->orWhere('last_name', 'ilike', "%{$term}%");
                        });
                });
            })
            ->latest('id');

        $page = $query->paginate(min(100, max(1, (int) ($filters['per_page'] ?? 20))));
        $totals = (clone $query)->toBase()
            ->reorder()
            ->selectRaw("
            count(*) as count,
            coalesce(sum(total),0) as total_amount,
            coalesce(sum(total) filter (where status = 'paid'),0) as paid_amount,
            coalesce(sum(total) filter (where status in ('unpaid','pending_payment')),0) as open_amount
        ")->first();

        return response()->json([
            'data' => InvoiceResource::collection($page->getCollection())->resolve(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'count' => (int) ($totals->count ?? 0),
                'total_amount' => (int) ($totals->total_amount ?? 0),
                'paid_amount' => (int) ($totals->paid_amount ?? 0),
                'open_amount' => (int) ($totals->open_amount ?? 0),
            ],
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function courseCatalog(string $term, int $limit): array
    {
        $courses = Course::query()
            ->with(['schedules', 'type', 'field', 'level'])
            ->when($term !== '', function ($query) use ($term) {
                $query->where(function ($inner) use ($term) {
                    $inner->where('title', 'ilike', "%{$term}%")
                        ->orWhereHas('type', fn ($type) => $type->where('name', 'ilike', "%{$term}%"))
                        ->orWhereHas('field', fn ($field) => $field->where('name', 'ilike', "%{$term}%"))
                        ->orWhereHas('level', fn ($level) => $level->where('name', 'ilike', "%{$term}%"));
                });
            })
            ->latest('id')
            ->limit($limit)
            ->get();

        return $courses->map(function (Course $course) {
            $scheduleLabel = $this->schedulePatternLabel($course->schedules);
            $title = $scheduleLabel ? "{$course->title} — {$scheduleLabel}" : $course->title;
            $parts = array_filter([
                number_format((int) $course->fee / 10, 0, '', ',').' تومان',
                $course->sessions_count ? $course->sessions_count.' جلسه' : null,
            ]);

            return [
                'key' => 'course-'.$course->id,
                'kind' => 'course',
                'id' => $course->id,
                'title' => $title,
                'subtitle' => implode(' · ', $parts),
                'fee' => (int) $course->fee,
                'schedule_label' => $scheduleLabel ?: null,
            ];
        })->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function laneCatalog(string $term, int $limit): array
    {
        $lanes = Lane::query()
            ->with('type')
            ->when($term !== '', function ($query) use ($term) {
                $query->where(function ($inner) use ($term) {
                    $inner->where('title', 'ilike', "%{$term}%")
                        ->orWhereHas('type', fn ($type) => $type->where('name', 'ilike', "%{$term}%"));
                });
            })
            ->latest('id')
            ->limit($limit)
            ->get();

        return $lanes->map(function (Lane $lane) {
            $parts = array_filter([
                $lane->type?->name,
                number_format((int) $lane->fee / 10, 0, '', ',').' تومان',
                $lane->min_people.' تا '.$lane->max_people.' نفر',
            ]);

            return [
                'key' => 'lane-'.$lane->id,
                'kind' => 'lane',
                'id' => $lane->id,
                'title' => $lane->title,
                'subtitle' => implode(' · ', $parts),
                'fee' => (int) $lane->fee,
                'schedule_label' => null,
            ];
        })->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function timeSlotCatalog(string $term, int $limit): array
    {
        $slots = TimeSlot::query()
            ->orderBy('starts_at')
            ->orderBy('gender')
            ->get();

        $mapped = $slots->map(function (TimeSlot $slot) {
            $gender = match ($slot->gender?->value ?? (string) $slot->gender) {
                'female' => 'بانوان',
                'male' => 'آقایان',
                default => '',
            };
            $period = match ($slot->period?->value ?? (string) $slot->period) {
                'morning' => 'صبح',
                'noon' => 'ظهر',
                default => '',
            };
            $starts = substr((string) $slot->starts_at, 0, 5);
            $ends = substr((string) $slot->ends_at, 0, 5);
            $title = trim(implode(' ', array_filter([$gender, "{$starts}-{$ends}", $period])));

            return [
                'key' => 'slot-'.$slot->id,
                'kind' => 'time_slot',
                'id' => $slot->id,
                'title' => $title !== '' ? $title : "سانس #{$slot->id}",
                'subtitle' => number_format((int) $slot->fee / 10, 0, '', ',').' تومان',
                'fee' => (int) $slot->fee,
                'schedule_label' => null,
                'search_blob' => mb_strtolower($title.' '.$gender.' '.$period),
            ];
        });

        if ($term !== '') {
            $needle = mb_strtolower($term);
            $mapped = $mapped->filter(fn (array $row) => str_contains($row['search_blob'], $needle));
        }

        return $mapped->take($limit)->map(function (array $row) {
            unset($row['search_blob']);

            return $row;
        })->values()->all();
    }

    private function schedulePatternLabel(?Collection $rows): string
    {
        if (! $rows || $rows->isEmpty()) {
            return '';
        }

        $days = $rows->pluck('weekday')->unique()->values();
        $even = collect(['sat', 'mon', 'wed']);
        $odd = collect(['sun', 'tue', 'thu']);
        if ($days->isNotEmpty() && $days->every(fn ($day) => $even->contains($day))) {
            return 'روزهای زوج';
        }
        if ($days->isNotEmpty() && $days->every(fn ($day) => $odd->contains($day))) {
            return 'روزهای فرد';
        }

        $labels = [
            'sat' => 'شنبه',
            'sun' => 'یکشنبه',
            'mon' => 'دوشنبه',
            'tue' => 'سه‌شنبه',
            'wed' => 'چهارشنبه',
            'thu' => 'پنجشنبه',
            'fri' => 'جمعه',
        ];

        return $days->map(fn ($day) => $labels[$day] ?? $day)->implode('، ');
    }
}
