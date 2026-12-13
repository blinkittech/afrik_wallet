<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_kyc_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('user_id')->unique()->constrained('users', 'uuid')->cascadeOnDelete();
            $table->uuid('reference')->unique();
            $table->text('legal_name');
            $table->text('date_of_birth');
            $table->string('nationality', 2);
            $table->string('residence_country', 2);
            $table->string('identity_document_type', 40);
            $table->text('identity_document_number');
            $table->string('status', 60)->default('draft');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users', 'uuid')->nullOnDelete();
            $table->text('review_notes')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->text('additional_information_request')->nullable();
            $table->text('additional_information_response')->nullable();
            $table->timestamp('additional_information_submitted_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'submitted_at']);
            $table->index('residence_country');
        });

        Schema::create('customer_kyc_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('kyc_profile_id')->constrained('customer_kyc_profiles')->cascadeOnDelete();
            $table->foreignUuid('uploaded_by')->constrained('users', 'uuid')->cascadeOnDelete();
            $table->string('document_type', 40);
            $table->string('original_filename');
            $table->string('storage_disk', 80);
            $table->string('storage_path', 1024);
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->string('verification_status', 30)->default('pending');
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users', 'uuid')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamps();
            $table->index(['kyc_profile_id', 'document_type', 'id']);
        });

        Schema::create('customer_kyc_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('kyc_profile_id')->constrained('customer_kyc_profiles')->cascadeOnDelete();
            $table->foreignUuid('reviewed_by')->constrained('users', 'uuid')->restrictOnDelete();
            $table->string('action', 60);
            $table->text('notes')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestamps();
            $table->index(['kyc_profile_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_kyc_reviews');
        Schema::dropIfExists('customer_kyc_documents');
        Schema::dropIfExists('customer_kyc_profiles');
    }
};
