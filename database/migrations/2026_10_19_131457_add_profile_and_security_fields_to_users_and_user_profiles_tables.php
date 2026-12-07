<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('profile_completed_at')->nullable();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_enabled_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('password_changed_at')->nullable();
        });

        Schema::table('user_profiles', function (Blueprint $table) {
            $table->foreignUuid('user_id')
                ->unique()
                ->constrained('users', 'uuid')
                ->cascadeOnDelete();

            $table->string('phone_e164', 20)->nullable()->unique();
            $table->char('country_code', 2)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('address_line_1')->nullable();
            $table->string('address_line_2')->nullable();
            $table->string('postal_code', 30)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('user_profiles', function (Blueprint $table) {
            $table->dropUnique(['phone_e164']);
            $table->dropConstrainedForeignId('user_id');

            $table->dropColumn([
                'phone_e164',
                'country_code',
                'city',
                'address_line_1',
                'address_line_2',
                'postal_code',
            ]);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'profile_completed_at',
                'two_factor_secret',
                'two_factor_recovery_codes',
                'two_factor_enabled_at',
                'last_login_at',
                'password_changed_at',
            ]);
        });
    }
};
