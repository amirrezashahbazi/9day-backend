<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('app_settings')->updateOrInsert(
            ['key' => 'invoice_tax_percent'],
            ['value' => '0', 'updated_at' => now(), 'created_at' => now()],
        );

        Schema::create('discount_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40);
            $table->string('title', 160);
            $table->string('type', 20); // percent|fixed
            $table->unsignedInteger('value'); // percent 1-100 or rial amount
            $table->unsignedInteger('max_uses')->nullable();
            $table->unsignedInteger('used_count')->default(0);
            $table->unsignedInteger('min_subtotal')->nullable();
            $table->timestamp('valid_from')->nullable();
            $table->timestamp('valid_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->jsonb('applies_to')->nullable(); // list of service types or null=all
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique('code');
            $table->index(['is_active', 'valid_from', 'valid_to'], 'discount_codes_active_window_index');
            $table->index(['created_by', 'created_at'], 'discount_codes_creator_index');
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40);
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 20);
            $table->string('service_type', 40);
            $table->nullableMorphs('related');
            $table->unsignedBigInteger('subtotal');
            $table->unsignedBigInteger('discount_amount')->default(0);
            $table->unsignedSmallInteger('tax_percent')->default(0);
            $table->unsignedBigInteger('tax_amount')->default(0);
            $table->unsignedBigInteger('total');
            $table->foreignId('discount_code_id')->nullable()->constrained('discount_codes')->nullOnDelete();
            $table->string('pos_terminal', 80)->nullable();
            $table->string('transaction_number', 80)->nullable();
            $table->string('tracking_number', 80)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique('number');
            $table->index(['user_id', 'status', 'created_at'], 'invoices_user_status_created_index');
            $table->index(['status', 'created_at'], 'invoices_status_created_index');
            $table->index(['service_type', 'created_at'], 'invoices_service_created_index');
            $table->index(['paid_at', 'created_at'], 'invoices_paid_created_index');
            $table->index('transaction_number', 'invoices_transaction_index');
            $table->index('tracking_number', 'invoices_tracking_index');
        });

        DB::statement("
            CREATE INDEX invoices_unpaid_user_index
            ON invoices (user_id, id DESC)
            WHERE status IN ('unpaid', 'pending_payment')
        ");

        // جلوگیری از ثبت دوباره‌ی همان تراکنش پوز روی فاکتورهای پرداخت‌شده
        DB::statement("
            CREATE UNIQUE INDEX invoices_paid_transaction_unique
            ON invoices (transaction_number)
            WHERE status = 'paid' AND transaction_number IS NOT NULL AND transaction_number <> ''
        ");

        Schema::create('invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->unsignedSmallInteger('row_number');
            $table->string('description', 255);
            $table->unsignedInteger('quantity')->default(1);
            $table->unsignedBigInteger('unit_amount');
            $table->unsignedBigInteger('line_total');
            $table->jsonb('meta')->nullable();
            $table->timestamps();

            $table->unique(['invoice_id', 'row_number']);
            $table->index(['invoice_id', 'id'], 'invoice_items_invoice_index');
        });

        Schema::create('discount_code_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('discount_code_id')->constrained('discount_codes')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('amount');
            $table->timestamps();

            $table->unique('invoice_id');
            $table->index(['discount_code_id', 'created_at'], 'discount_usages_code_created_index');
            $table->index(['user_id', 'created_at'], 'discount_usages_user_created_index');
            $table->index(['applied_by', 'created_at'], 'discount_usages_applied_created_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discount_code_usages');
        Schema::dropIfExists('invoice_items');
        DB::statement('DROP INDEX IF EXISTS invoices_paid_transaction_unique');
        DB::statement('DROP INDEX IF EXISTS invoices_unpaid_user_index');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('discount_codes');
        DB::table('app_settings')->where('key', 'invoice_tax_percent')->delete();
    }
};
