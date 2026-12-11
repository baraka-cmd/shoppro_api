<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seller_kyc_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('supersedes_id')->nullable()
                ->constrained('seller_kyc_submissions')->nullOnDelete();
            $table->string('reference', 40)->unique();
            $table->unsignedInteger('version');
            $table->string('identity_type', 30);
            $table->string('status', 30)->index();
            $table->text('seller_notes')->nullable();
            $table->text('decision_reason')->nullable();
            $table->text('internal_notes')->nullable();
            $table->foreignId('claimed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('claimed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('submitted_at')->useCurrent();
            $table->timestamps();

            $table->index(['seller_id', 'version']);
            $table->index(['status', 'submitted_at']);
        });

        Schema::create('seller_kyc_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')
                ->constrained('seller_kyc_submissions')->cascadeOnDelete();
            $table->string('document_type', 40);
            $table->string('document_path', 255);
            $table->string('original_name', 255);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('file_size');
            $table->text('document_number_encrypted')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('uploaded_at');
            $table->timestamps();

            $table->unique(['submission_id', 'document_type']);
        });

        Schema::create('seller_kyc_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')
                ->constrained('seller_kyc_submissions')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 40);
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->text('reason')->nullable();
            $table->timestamps();

            $table->index(['submission_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seller_kyc_reviews');
        Schema::dropIfExists('seller_kyc_documents');
        Schema::dropIfExists('seller_kyc_submissions');
    }
};
