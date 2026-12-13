<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_kyc_profiles', function (Blueprint $table): void {
            $table->string('status_before_suspension', 60)->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->foreignUuid('suspended_by')->nullable()->constrained('users', 'uuid')->nullOnDelete();
            $table->text('suspension_reason')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignUuid('revoked_by')->nullable()->constrained('users', 'uuid')->nullOnDelete();
            $table->text('revocation_reason')->nullable();
            $table->index(['status', 'suspended_at']);
        });
    }

    public function down(): void
    {
        Schema::table('customer_kyc_profiles', function (Blueprint $table): void {
            $table->dropIndex(['status', 'suspended_at']);
            $table->dropConstrainedForeignId('suspended_by');
            $table->dropConstrainedForeignId('revoked_by');
            $table->dropColumn([
                'status_before_suspension', 'suspended_at', 'suspension_reason',
                'revoked_at', 'revocation_reason',
            ]);
        });
    }
};
