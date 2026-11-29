<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Kalfa tanıtım sitesinden gelen demo talepleri (pazarlama dönüşümü). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demo_requests', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('company');
            $t->string('phone', 30);
            $t->string('email')->nullable();
            $t->string('city', 50);
            $t->string('field_sales', 10)->nullable();      // saha satışçı sayısı aralığı
            $t->text('message')->nullable();
            $t->string('utm_source', 100)->nullable();
            $t->string('utm_medium', 100)->nullable();
            $t->string('utm_campaign', 150)->nullable();
            $t->string('utm_term', 150)->nullable();
            $t->string('gclid', 255)->nullable();            // Google Ads tıklama kimliği (çevrimdışı dönüşüm yüklemesi için)
            $t->string('fbclid', 255)->nullable();
            $t->string('landing_page')->nullable();
            $t->boolean('kvkk_consent')->default(false);
            $t->string('status', 20)->default('new');       // new | contacted | demo_done | won | lost
            $t->string('ip', 45)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demo_requests');
    }
};
