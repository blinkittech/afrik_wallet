<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('developer_compliance_applications', function (Blueprint $table): void {
            $table->text('additional_information_response')->nullable();
            $table->string('registration_country', 120)->nullable()->change();
            $table->string('operating_country', 120)->change();
        });
    }

    public function down(): void
    {
        Schema::table('developer_compliance_applications', function (Blueprint $table): void {
            $table->dropColumn('additional_information_response');
            // Country columns intentionally remain widened to avoid truncating
            // country names that may already have been submitted.
        });
    }
};
