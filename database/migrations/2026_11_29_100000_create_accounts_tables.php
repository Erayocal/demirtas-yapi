<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cari hesaplar ve cari hareketler.
 * Tutarlar KURUŞ (bigint). Bakiye hiçbir yerde saklanmaz; daima hareketlerin toplamıdır:
 *   bakiye = SUM(debit) - SUM(credit)   (+ ise cari bize borçlu)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->enum('type', ['customer', 'supplier']);
            $t->string('name');
            $t->string('tax_id', 11)->nullable()->index();
            $t->string('tax_id_type', 4)->nullable();          // VKN | TCKN
            $t->string('tax_office')->nullable();
            $t->string('phone', 20)->nullable();
            $t->string('email')->nullable();
            $t->string('city', 50)->nullable();
            $t->string('district', 50)->nullable();
            $t->char('currency', 3)->default('TRY');           // cari kendi dövizinde mi çalışıyor
            $t->bigInteger('risk_limit')->nullable();          // kuruş; null + risk_unlimited=false olmaz
            $t->boolean('risk_unlimited')->default(false);
            $t->unsignedSmallInteger('payment_term_days')->default(30);
            $t->boolean('cash_only')->default(false);          // "Peşin çalış"
            $t->boolean('sales_blocked')->default(false);      // "Konkordato, mal verme"
            $t->boolean('is_active')->default(true);
            $t->foreignId('salesperson_id')->nullable()->constrained('users')->nullOnDelete();
            $t->date('last_activity_date')->nullable();
            $t->text('note')->nullable();
            $t->string('legacy_key', 40)->nullable()->unique(); // aktarım idempotency anahtarı
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('account_transactions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained()->restrictOnDelete();
            $t->date('date')->index();
            $t->date('due_date')->index();                     // yaşlandırma vadeye göre yapılır
            $t->string('type', 30);                            // opening | sales_invoice | purchase_invoice | payment | refund | fx_difference
            $t->nullableMorphs('document');                    // Invoice, Payment ...
            $t->string('description')->nullable();
            $t->bigInteger('debit')->default(0);               // TL kuruş, cariyi borçlandırır
            $t->bigInteger('credit')->default(0);              // TL kuruş, cariyi alacaklandırır
            $t->char('currency', 3)->default('TRY');
            $t->bigInteger('fx_amount')->nullable();           // döviz cinsinden (sent), işaretli: + borç
            $t->decimal('fx_rate', 12, 6)->nullable();         // TCMB döviz satış
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('legacy_key', 40)->nullable()->unique();
            $t->timestamps();
            $t->index(['account_id', 'date']);
        });

        Schema::create('exchange_rates', function (Blueprint $t) {
            $t->id();
            $t->date('date');
            $t->char('currency', 3);
            $t->decimal('buying', 12, 6);
            $t->decimal('selling', 12, 6);
            $t->string('source', 20)->default('TCMB');
            $t->timestamps();
            $t->unique(['date', 'currency']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
        Schema::dropIfExists('account_transactions');
        Schema::dropIfExists('accounts');
    }
};
