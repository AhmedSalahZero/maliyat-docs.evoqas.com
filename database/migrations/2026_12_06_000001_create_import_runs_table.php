<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// ══════════════════════════════════════════════════════════════════
//  One row per Excel upload to a settings list (customers, vendors,
//  owners, items). The queued job (ProcessImportJob) moves it
//  through its states and the upload dialog polls it for progress
//  and for the per-row errors.
//
//    status          pending → validating → saving → completed
//                    or failed_validation (nothing saved) / failed
//    total_rows      non-empty data rows in the file
//    processed_rows  rows checked so far (drives the progress bar)
//    errors          [{row, column, value, message}], first 500 only
//    error_count     the real number of problems found
// ══════════════════════════════════════════════════════════════════
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('entity', 30);
            $table->string('file_path');
            $table->string('original_name');
            $table->string('status', 30)->default('pending');
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            $table->json('errors')->nullable();
            $table->unsignedInteger('error_count')->default(0);
            $table->string('failure_message')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'entity', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_runs');
    }
};
