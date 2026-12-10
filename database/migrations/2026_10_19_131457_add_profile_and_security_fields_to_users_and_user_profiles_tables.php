
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
            $table->text('api_token_hash')->nullable()->unique();
            $table->timestamp('api_token_expires_at')->nullable();
            $table->timestamp('api_token_last_used_at')->nullable();
            $table->text('api_auth_challenge_hash')->nullable();
            $table->timestamp('api_auth_challenge_expires_at')->nullable();
            $table->unsignedTinyInteger('api_auth_challenge_attempts')->default(0);
            $table->text('two_factor_setup_secret')->nullable();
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
        /*
        |--------------------------------------------------------------------------
        | Rollback user_profiles
        |--------------------------------------------------------------------------
        */

        if (Schema::hasTable('user_profiles')) {
            $profileColumns = [
                'phone_e164',
                'country_code',
                'city',
                'address_line_1',
                'address_line_2',
                'postal_code',
                'user_id',
            ];

            $existingProfileColumns = array_values(array_filter(
                $profileColumns,
                fn (string $column): bool =>
                    Schema::hasColumn('user_profiles', $column)
            ));

            // Drop foreign keys before dropping their columns.
            if (Schema::hasColumn('user_profiles', 'user_id')) {
                foreach (Schema::getForeignKeys('user_profiles') as $foreignKey) {
                    if (
                        in_array('user_id', $foreignKey['columns'], true)
                        && !empty($foreignKey['name'])
                    ) {
                        Schema::table('user_profiles', function (Blueprint $table) use ($foreignKey) {
                            $table->dropForeign($foreignKey['name']);
                        });
                    }
                }
            }

            /*
             * PostgreSQL unique constraints must be dropped as constraints,
             * not as indexes.
             */
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement(
                    'ALTER TABLE user_profiles DROP CONSTRAINT IF EXISTS user_profiles_phone_e164_unique'
                );

                DB::statement(
                    'ALTER TABLE user_profiles DROP CONSTRAINT IF EXISTS user_profiles_user_id_unique'
                );
            }

            // Drop remaining indexes associated with migration columns.
            foreach (Schema::getIndexes('user_profiles') as $index) {
                if (
                    !empty($index['name'])
                    && array_intersect($index['columns'], $existingProfileColumns)
                ) {
                    Schema::table('user_profiles', function (Blueprint $table) use ($index) {
                        if (!empty($index['unique'])) {
                            $table->dropUnique($index['name']);
                        } else {
                            $table->dropIndex($index['name']);
                        }
                    });
                }
            }

            // Remove only columns introduced by this migration.
            if ($existingProfileColumns !== []) {
                Schema::table('user_profiles', function (Blueprint $table) use ($existingProfileColumns) {
                    $table->dropColumn($existingProfileColumns);
                });
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Rollback users
        |--------------------------------------------------------------------------
        */

        if (Schema::hasTable('users')) {
            $userColumns = [
                'profile_completed_at',
                'two_factor_secret',
                'two_factor_recovery_codes',
                'two_factor_enabled_at',
                'last_login_at',
                'password_changed_at',
                'api_token_hash',
                'api_token_expires_at',
                'api_token_last_used_at',
                'api_auth_challenge_hash',
                'api_auth_challenge_expires_at',
                'api_auth_challenge_attempts',
                'two_factor_setup_secret',
            ];

            $existingUserColumns = array_values(array_filter(
                $userColumns,
                fn (string $column): bool =>
                    Schema::hasColumn('users', $column)
            ));

            /*
             * Handle the unique constraint separately on PostgreSQL.
             */
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement(
                    'ALTER TABLE users DROP CONSTRAINT IF EXISTS users_api_token_hash_unique'
                );
            }

            // Drop remaining indexes associated with migration columns.
            foreach (Schema::getIndexes('users') as $index) {
                if (
                    !empty($index['name'])
                    && array_intersect($index['columns'], $existingUserColumns)
                ) {
                    Schema::table('users', function (Blueprint $table) use ($index) {
                        if (!empty($index['unique'])) {
                            $table->dropUnique($index['name']);
                        } else {
                            $table->dropIndex($index['name']);
                        }
                    });
                }
            }

            // Remove only columns introduced by this migration.
            if ($existingUserColumns !== []) {
                Schema::table('users', function (Blueprint $table) use ($existingUserColumns) {
                    $table->dropColumn($existingUserColumns);
                });
            }
        }
    }
};
