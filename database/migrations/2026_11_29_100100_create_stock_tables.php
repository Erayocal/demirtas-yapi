<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ürünler, depolar ve stok hareketleri.
 * Miktarlar MİLLİ-BİRİM (bigint, ×1000) ve daima ürünün TEMEL biriminde.
 * Stok miktarı hiçbir yerde saklanmaz: stok = SUM(stock_movements.qty).
 * "X tarihinde Y deposunda kaç adet vardı?" = aynı toplam, moved_at <= X filtresiyle.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouses', function (Blueprint $t) {
            $t->id();
            $t->string('code', 10)->unique();      // MERKEZ | OSB
            $t->string('name');
            $t->timestamps();
        });

        Schema::create('products', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name');
            $t->string('category', 50)->index();
            $t->string('unit', 10);                                     // temel birim: TORBA, KG, ADET...
            $t->unsignedTinyInteger('vat_rate');                        // 0 | 1 | 10 | 20
            $t->bigInteger('cost_price')->nullable();                   // kuruş, KDV hariç, temel birim başına
            $t->bigInteger('sale_price')->nullable();                   // null = fiyatsız, satılamaz
            $t->bigInteger('critical_stock')->nullable();               // milli-birim
            $t->string('barcode', 14)->nullable()->unique();
            $t->foreignId('supplier_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $t->boolean('is_active')->default(true);
            $t->string('legacy_key', 40)->nullable()->unique();
            $t->timestamps();
            $t->softDeletes();
        });

        // 1 [unit] = factor_num / factor_den [temel birim]
        Schema::create('product_units', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->string('unit', 10);
            $t->unsignedInteger('factor_num');
            $t->unsignedInteger('factor_den');
            $t->unique(['product_id', 'unit']);
        });

        Schema::create('stock_movements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $t->bigInteger('qty');                                      // + giriş, − çıkış (milli)
            $t->string('type', 20);                                     // opening | purchase | sale | transfer_in | transfer_out | count_adjustment | return
            $t->dateTime('moved_at')->index();
            $t->nullableMorphs('document');
            $t->uuid('transfer_group')->nullable()->index();           // transferin iki bacağını bağlar
            $t->string('note')->nullable();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('legacy_key', 40)->nullable()->unique();
            $t->timestamps();
            $t->index(['product_id', 'warehouse_id', 'moved_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('product_units');
        Schema::dropIfExists('products');
        Schema::dropIfExists('warehouses');
    }
};
