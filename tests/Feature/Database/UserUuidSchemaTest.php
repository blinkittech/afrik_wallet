<?php

namespace Tests\Feature\Database;

use App\Models\User;
use App\Services\Activity\ActivityLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Tests\TestCase;

class UserUuidSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_primary_key_is_a_uuid(): void
    {
        $user = User::factory()->create();

        $this->assertTrue(Str::isUuid((string) $user->getKey()));
        $this->assertTrue(Schema::hasColumn('users', 'uuid'));
        $this->assertFalse(Schema::hasColumn('users', 'id'), 'users.id must not exist.');
        $this->assertSame('uuid', Schema::getColumnType('users', 'uuid'));
        $this->assertSame($user->getKey(), $user->uuid);
    }

    public function test_all_user_foreign_key_columns_exist_and_are_uuid_typed(): void
    {
        $columns = [
            'user_profiles' => ['user_id'],
            'wallets' => ['user_id'],
            'bitcoin_transactions' => ['user_id'],
            'bitcoin_payouts' => ['user_id'],
            'bitcoin_notification_events' => ['user_id'],
            'ledger_accounts' => ['user_id'],
            'btc_mobile_money_payouts' => ['user_id'],
            'lightning_payments' => ['user_id'],
            'developer_accounts' => ['user_id', 'live_reviewed_by', 'suspended_by'],
            'developer_api_keys' => ['user_id'],
            'developer_api_requests' => ['user_id'],
            'developer_payment_requests' => ['user_id'],
            'developer_mobile_money_api_requests' => ['user_id'],
            'developer_lightning_api_requests' => ['user_id'],
            'activity_logs' => ['user_id'],
            'ip_blocks' => ['blocked_by'],
            'developer_compliance_applications' => ['reviewed_by'],
            'developer_compliance_documents' => ['uploaded_by', 'reviewed_by'],
        ];

        foreach ($columns as $table => $fields) {
            $this->assertTrue(Schema::hasTable($table), "Expected table {$table} to exist after a fresh migration.");

            foreach ($fields as $field) {
                $this->assertTrue(
                    Schema::hasColumn($table, $field),
                    "Expected {$table}.{$field} to exist after a fresh migration."
                );
                $this->assertSame(
                    'uuid',
                    Schema::getColumnType($table, $field),
                    "{$table}.{$field} must use the UUID type."
                );
            }
        }
    }

    public function test_user_foreign_keys_reference_users_uuid_primary_key(): void
    {
        $foreignKeys = DB::select(<<<'SQL'
            SELECT
                child.relname AS table_name,
                child_column.attname AS column_name,
                parent.relname AS referenced_table,
                parent_column.attname AS referenced_column
            FROM pg_constraint constraint_row
            JOIN pg_class child ON child.oid = constraint_row.conrelid
            JOIN pg_class parent ON parent.oid = constraint_row.confrelid
            JOIN LATERAL unnest(constraint_row.conkey) WITH ORDINALITY child_key(attnum, ordinality) ON true
            JOIN LATERAL unnest(constraint_row.confkey) WITH ORDINALITY parent_key(attnum, ordinality)
                ON parent_key.ordinality = child_key.ordinality
            JOIN pg_attribute child_column
                ON child_column.attrelid = child.oid AND child_column.attnum = child_key.attnum
            JOIN pg_attribute parent_column
                ON parent_column.attrelid = parent.oid AND parent_column.attnum = parent_key.attnum
            WHERE constraint_row.contype = 'f'
              AND parent.relname = 'users'
              AND child.relnamespace = current_schema()::regnamespace
        SQL);

        $actual = collect($foreignKeys)
            ->map(fn (object $row): string => "{$row->table_name}.{$row->column_name}={$row->referenced_table}.{$row->referenced_column}")
            ->all();

        $this->assertNotEmpty($actual, 'Expected user foreign keys to be present.');

        foreach ($actual as $reference) {
            $this->assertStringEndsWith('=users.uuid', $reference, "Unexpected user foreign key target: {$reference}");
        }

        $expected = [
            'user_profiles.user_id',
            'wallets.user_id',
            'bitcoin_transactions.user_id',
            'bitcoin_payouts.user_id',
            'bitcoin_notification_events.user_id',
            'ledger_accounts.user_id',
            'btc_mobile_money_payouts.user_id',
            'lightning_payments.user_id',
            'developer_accounts.user_id',
            'developer_accounts.live_reviewed_by',
            'developer_accounts.suspended_by',
            'developer_api_keys.user_id',
            'developer_api_requests.user_id',
            'developer_payment_requests.user_id',
            'developer_mobile_money_api_requests.user_id',
            'developer_lightning_api_requests.user_id',
            'activity_logs.user_id',
            'ip_blocks.blocked_by',
            'developer_compliance_applications.reviewed_by',
            'developer_compliance_documents.uploaded_by',
            'developer_compliance_documents.reviewed_by',
        ];
        $actualColumns = collect($actual)
            ->map(fn (string $reference): string => explode('=', $reference, 2)[0])
            ->all();

        foreach ($expected as $reference) {
            $this->assertContains($reference, $actualColumns, "Expected {$reference} to reference users.uuid.");
        }
    }

    public function test_activity_logs_store_the_user_uuid_in_user_id(): void
    {
        $user = User::factory()->create();
        $request = Request::create('/api/test', 'GET');

        app(ActivityLogger::class)->log(
            'authentication.uuid_test',
            $user,
            'Verify activity logging uses the UUID primary key.',
            [],
            $request
        );

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $user->uuid,
            'event' => 'authentication.uuid_test',
        ]);
    }

    public function test_user_and_wallet_relationships_resolve_using_uuid(): void
    {
        $user = User::factory()->create();
        $wallet = $user->wallets()->create([
            'asset' => 'BTC',
            'network' => 'testnet4',
            'status' => 'active',
        ]);

        $this->assertSame($user->getKey(), $wallet->fresh()->user->getKey());
        $this->assertTrue($user->wallets()->whereKey($wallet->getKey())->exists());
    }
}
