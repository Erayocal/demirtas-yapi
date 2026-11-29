<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sipariş -> İrsaliye (kısmi sevk) -> Fatura -> Tahsilat zinciri.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Belge numarası sayaçları (aynı anda iki fatura aynı numarayı alamasın diye satır kilidiyle artırılır)
        Schema::create('sequences', function (Blueprint $t) {
            $t->string('name', 30);
            $t->unsignedSmallInteger('year');
            $t->unsignedBigInteger('value')->default(0);
            $t->primary(['name', 'year']);
        });

        Schema::create('orders', function (Blueprint $t) {
            $t->id();
            $t->string('number', 20)->unique();
            $t->uuid('client_uuid')->unique();          // mobil uygulama üretir: aynı sipariş iki kez oluşamaz
            $t->foreignId('account_id')->constrained()->restrictOnDelete();
            $t->foreignId('salesperson_id')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('warehouse_id')->constrained();
            $t->date('order_date');
            // draft | pending_approval | approved | partially_shipped | shipped | cancelled | rejected
            $t->string('status', 20)->index();
            $t->string('general_discount_type', 6)->nullable();   // pct | amount
            $t->decimal('general_discount_value', 12, 2)->default(0);
            $t->bigInteger('general_discount_applied')->default(0);  // kısmi faturalarda kullanılan tutar iskonto, kuruş
            $t->bigInteger('total')->default(0);                  // kuruş, KDV dahil (bilgi amaçlı)
            $t->string('approval_reason')->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->string('source', 10)->default('web');             // web | mobile
            $t->text('note')->nullable();
            $t->timestamps();
        });

        Schema::create('order_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained();
            $t->string('unit', 10);                    // girilen birim (KG, TORBA...)
            $t->bigInteger('qty');                     // girilen birimde, milli
            $t->bigInteger('base_qty');                // temel birimde, milli
            $t->bigInteger('unit_price');              // girilen birim başına, kuruş, KDV hariç
            $t->unsignedSmallInteger('discount_bp')->default(0);  // satır iskontosu, baz puan (1250 = %12,5)
            $t->unsignedTinyInteger('vat_rate');
            $t->bigInteger('shipped_base_qty')->default(0);       // sevk edilen, temel birim milli
        });

        Schema::create('dispatches', function (Blueprint $t) {      // irsaliye
            $t->id();
            $t->string('number', 20)->unique();
            $t->foreignId('order_id')->constrained()->restrictOnDelete();
            $t->foreignId('warehouse_id')->constrained();
            $t->dateTime('dispatched_at');
            $t->foreignId('invoice_id')->nullable();               // faturalanınca dolar
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('dispatch_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('dispatch_id')->constrained()->cascadeOnDelete();
            $t->foreignId('order_line_id')->constrained();
            $t->bigInteger('base_qty');
        });

        Schema::create('invoices', function (Blueprint $t) {
            $t->id();
            $t->string('number', 16)->unique();         // GİB formatı: ABC2026000000001
            $t->uuid('uuid')->unique();                 // e-Fatura ETTN
            $t->string('direction', 8)->default('sales');  // sales | purchase
            $t->foreignId('account_id')->constrained()->restrictOnDelete();
            $t->date('issue_date');
            $t->date('due_date');
            $t->char('currency', 3)->default('TRY');
            $t->decimal('fx_rate', 12, 6)->nullable();
            $t->bigInteger('gross_total');
            $t->bigInteger('line_discount_total');
            $t->bigInteger('general_discount_total');
            $t->bigInteger('tax_base_total');
            $t->bigInteger('vat_total');
            $t->bigInteger('grand_total');
            $t->json('vat_breakdown');                  // {"20": {"base":..,"vat":..}, "10": ...}
            $t->string('status', 12)->default('issued');   // issued | cancelled
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('invoice_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained();
            $t->foreignId('dispatch_line_id')->nullable();
            $t->string('unit', 10);
            $t->bigInteger('qty');
            $t->bigInteger('unit_price');
            $t->unsignedSmallInteger('discount_bp');
            $t->unsignedTinyInteger('vat_rate');
            $t->bigInteger('gross');
            $t->bigInteger('line_discount');
            $t->bigInteger('general_discount_share');
            $t->bigInteger('tax_base');
            $t->bigInteger('vat');
            $t->bigInteger('unit_cost')->nullable();    // kârlılık için fatura anındaki maliyet
        });

        Schema::create('payments', function (Blueprint $t) {      // tahsilat ve tediye
            $t->id();
            $t->string('number', 20)->unique();
            $t->foreignId('account_id')->constrained()->restrictOnDelete();
            $t->string('direction', 8)->default('in');            // in = tahsilat, out = ödeme
            $t->string('method', 10);                             // cash | transfer | card | cheque
            $t->date('date');
            $t->bigInteger('amount');                             // kuruş TL
            $t->char('currency', 3)->default('TRY');
            $t->bigInteger('fx_amount')->nullable();
            $t->decimal('fx_rate', 12, 6)->nullable();
            // Çek alanları
            $t->date('cheque_due_date')->nullable()->index();
            $t->string('cheque_bank')->nullable();
            $t->string('cheque_number')->nullable();
            $t->string('cheque_status', 12)->nullable();          // portfolio | collected | bounced | endorsed
            $t->string('description')->nullable();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['sequences', 'payments', 'invoice_lines', 'invoices', 'dispatch_lines', 'dispatches', 'order_lines', 'orders'] as $tb) {
            Schema::dropIfExists($tb);
        }
    }
};
