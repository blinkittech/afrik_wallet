<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Afrik uses users.uuid as the sole user primary key.
     *
     * PostgreSQL updates existing foreign-key references automatically when
     * the referenced primary-key column is renamed. Child columns such as
     * user_id remain unchanged, including their existing values.
     */
    public function up(): void
    {
        $hasId = Schema::hasColumn('users', 'id');
        $hasUuid = Schema::hasColumn('users', 'uuid');

        if ($hasId && ! $hasUuid) {
            Schema::table('users', function (Blueprint $table): void {
                $table->renameColumn('id', 'uuid');
            });

            return;
        }

        if (! $hasId && $hasUuid) {
            return;
        }

        if ($hasId && $hasUuid) {
            throw new RuntimeException(
                'Both users.id and users.uuid exist. Resolve the duplicate user identity columns before running this migration.'
            );
        }

        throw new RuntimeException(
            'Neither users.id nor users.uuid exists. The users table does not match the expected Afrik schema.'
        );
    }

    public function down(): void
    {
        $hasId = Schema::hasColumn('users', 'id');
        $hasUuid = Schema::hasColumn('users', 'uuid');

        if (! $hasId && $hasUuid) {
            Schema::table('users', function (Blueprint $table): void {
                $table->renameColumn('uuid', 'id');
            });
        }
    }
};
