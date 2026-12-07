
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
         * Developer accounts
         *
         * A customer can activate Developer Mode without
         * automatically receiving permission to use live APIs.
         */
        Schema::create('developer_accounts', function (Blueprint $table): void {
            $table->id();

            $table->foreignUuid('user_id')
                ->unique()
                ->constrained('users', 'uuid')
                ->cascadeOnDelete();

            // active | suspended
            $table->string('status', 40)->default('active');

            $table->timestamp('activated_at')->nullable();

            // not_requested | pending | under_review |
            // additional_information_required | approved | rejected
            $table->string('live_access_status', 60)
                ->default('not_requested');

            $table->timestamp('live_requested_at')->nullable();

            $table->timestamp('live_reviewed_at')->nullable();

            $table->foreignUuid('live_reviewed_by')
                ->nullable()
                ->constrained('users', 'uuid')
                ->nullOnDelete();

            $table->text('live_rejection_reason')->nullable();

            $table->timestamp('suspended_at')->nullable();

            $table->foreignUuid('suspended_by')
                ->nullable()
                ->constrained('users', 'uuid')
                ->nullOnDelete();

            $table->text('suspension_reason')->nullable();

            $table->timestamps();

            $table->index(['status', 'live_access_status']);
        });

        /*
         * Developer compliance applications
         *
         * Every new application is stored independently.
         * Previous applications and their review decisions
         * remain available for auditing.
         */
        Schema::create('developer_compliance_applications', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('developer_account_id')
                ->constrained('developer_accounts')
                ->cascadeOnDelete();

            $table->uuid('reference')->unique();

            // individual | business
            $table->string('applicant_type', 30);

            $table->string('business_name')->nullable();

            $table->string('business_type', 100)->nullable();

            $table->string('business_registration_status', 50)
                ->default('not_registered');

            $table->string('business_registration_number')->nullable();

            $table->string('registration_country', 2)->nullable();

            $table->string('operating_country', 2);

            $table->string('website')->nullable();

            $table->string('contact_phone', 40)->nullable();

            $table->text('business_description')->nullable();

            $table->text('intended_use_case');

            $table->string('expected_monthly_volume', 80);

            $table->jsonb('operating_countries')->nullable();

            $table->jsonb('target_customer_types')->nullable();

            $table->jsonb('requested_services')->nullable();

            $table->jsonb('compliance_answers')->nullable();

            // submitted | under_review |
            // additional_information_required |
            // approved | rejected | withdrawn
            $table->string('status', 60)->default('submitted');

            $table->timestamp('submitted_at')->nullable();

            $table->timestamp('reviewed_at')->nullable();

            $table->foreignUuid('reviewed_by')
                ->nullable()
                ->constrained('users', 'uuid')
                ->nullOnDelete();

            $table->text('review_notes')->nullable();

            $table->text('rejection_reason')->nullable();

            $table->text('additional_information_request')->nullable();

            $table->timestamp('additional_information_requested_at')->nullable();

            $table->timestamp('additional_information_submitted_at')->nullable();

            $table->timestamp('terms_accepted_at')->nullable();

            $table->timestamps();

            $table->index(['developer_account_id', 'status']);

            $table->index(['status', 'submitted_at']);

            $table->index('reviewed_by');
        });

        /*
         * Compliance documents
         *
         * Store document metadata and private storage paths,
         * never public URLs or document contents in the database.
         */
        Schema::create('developer_compliance_documents', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('application_id')
                ->constrained('developer_compliance_applications')
                ->cascadeOnDelete();

            $table->foreignUuid('uploaded_by')
                ->nullable()
                ->constrained('users', 'uuid')
                ->nullOnDelete();

            $table->string('document_type', 80);

            $table->string('original_filename');

            $table->string('storage_disk', 50)->default('local');

            $table->string('storage_path');

            $table->string('mime_type', 150);

            $table->unsignedBigInteger('size_bytes');

            $table->char('sha256', 64)->nullable();

            // pending | accepted | rejected
            $table->string('verification_status', 30)
                ->default('pending');

            $table->foreignUuid('reviewed_by')
                ->nullable()
                ->constrained('users', 'uuid')
                ->nullOnDelete();

            $table->timestamp('reviewed_at')->nullable();

            $table->text('review_notes')->nullable();

            $table->timestamps();

            $table->index(['application_id', 'verification_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('developer_compliance_documents');

        Schema::dropIfExists('developer_compliance_applications');

        Schema::dropIfExists('developer_accounts');
    }
};
