<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Kim, neyi, ne zaman ekledi / değiştirdi / sildi
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('event', 20);                 // created | updated | deleted | login | approved ...
            $t->string('auditable_type');
            $t->unsignedBigInteger('auditable_id')->nullable();
            $t->json('old_values')->nullable();
            $t->json('new_values')->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('user_agent')->nullable();
            $t->timestamp('created_at')->useCurrent()->index();
            $t->index(['auditable_type', 'auditable_id']);
        });

        Schema::create('import_runs', function (Blueprint $t) {
            $t->id();
            $t->string('file_name');
            $t->string('file_sha1', 40);
            $t->json('summary');
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('import_row_results', function (Blueprint $t) {
            $t->id();
            $t->foreignId('import_run_id')->constrained()->cascadeOnDelete();
            $t->string('sheet', 20);
            $t->unsignedInteger('excel_row');
            $t->string('original_code')->nullable();
            $t->string('name');
            $t->string('status', 30)->index();
            $t->string('new_code')->nullable();
            $t->text('corrections')->nullable();
            $t->text('warnings')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_row_results');
        Schema::dropIfExists('import_runs');
        Schema::dropIfExists('audit_logs');
    }
};
