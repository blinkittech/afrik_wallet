<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            throw new \RuntimeException('AFRIK ledger integrity enforcement requires PostgreSQL.');
        }

        // Fail safely rather than installing enforcement over inconsistent history.
        DB::unprepared(<<<'SQL'
DO $$
DECLARE
    invalid_journal RECORD;
BEGIN
    SELECT
        t.id,
        COUNT(e.id) AS entry_count,
        COALESCE(SUM(e.amount_sats) FILTER (WHERE e.direction = 'debit'), 0) AS debit_total,
        COALESCE(SUM(e.amount_sats) FILTER (WHERE e.direction = 'credit'), 0) AS credit_total
    INTO invalid_journal
    FROM ledger_transactions t
    LEFT JOIN ledger_entries e ON e.ledger_transaction_id = t.id
    GROUP BY t.id
    HAVING
        COUNT(e.id) < 2
        OR COALESCE(SUM(e.amount_sats) FILTER (WHERE e.direction = 'debit'), 0)
            <> COALESCE(SUM(e.amount_sats) FILTER (WHERE e.direction = 'credit'), 0)
        OR COUNT(e.id) FILTER (
            WHERE e.id IS NOT NULL
              AND (e.direction NOT IN ('debit', 'credit') OR e.amount_sats <= 0)
        ) > 0
    ORDER BY t.id
    LIMIT 1;

    IF FOUND THEN
        RAISE EXCEPTION
            'Cannot enable AFRIK ledger integrity: existing journal % has % entries, debits %, credits %.',
            invalid_journal.id,
            invalid_journal.entry_count,
            invalid_journal.debit_total,
            invalid_journal.credit_total
            USING ERRCODE = '23514';
    END IF;

    IF EXISTS (
        SELECT 1
          FROM ledger_entries e
          JOIN ledger_transactions t ON t.id = e.ledger_transaction_id
          JOIN ledger_accounts a ON a.id = e.ledger_account_id
         WHERE a.asset IS DISTINCT FROM t.asset
            OR (a.network IS NOT NULL AND a.network IS DISTINCT FROM t.network)
    ) THEN
        RAISE EXCEPTION 'Cannot enable AFRIK ledger integrity: existing entries contain account/journal asset or network mismatches.'
            USING ERRCODE = '23514';
    END IF;
END;
$$;
SQL);

        DB::statement(<<<'SQL'
ALTER TABLE ledger_entries
    ADD CONSTRAINT ledger_entries_direction_check
        CHECK (direction IN ('debit', 'credit')),
    ADD CONSTRAINT ledger_entries_amount_positive_check
        CHECK (amount_sats > 0)
SQL);

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION afrik_assert_ledger_journal_balanced(p_ledger_transaction_id BIGINT)
RETURNS VOID
LANGUAGE plpgsql
AS $$
DECLARE
    v_entry_count BIGINT;
    v_debit_total NUMERIC;
    v_credit_total NUMERIC;
BEGIN
    SELECT
        COUNT(*),
        COALESCE(SUM(amount_sats) FILTER (WHERE direction = 'debit'), 0),
        COALESCE(SUM(amount_sats) FILTER (WHERE direction = 'credit'), 0)
    INTO v_entry_count, v_debit_total, v_credit_total
    FROM ledger_entries
    WHERE ledger_transaction_id = p_ledger_transaction_id;

    IF v_entry_count < 2 THEN
        RAISE EXCEPTION 'Ledger journal % must contain at least two entries.', p_ledger_transaction_id
            USING ERRCODE = '23514', CONSTRAINT = 'ledger_transactions_balanced_check';
    END IF;

    IF v_debit_total <> v_credit_total THEN
        RAISE EXCEPTION 'Ledger journal % is unbalanced: debits %, credits %.',
            p_ledger_transaction_id, v_debit_total, v_credit_total
            USING ERRCODE = '23514', CONSTRAINT = 'ledger_transactions_balanced_check';
    END IF;
END;
$$;

CREATE OR REPLACE FUNCTION afrik_check_ledger_journal_balance_trigger()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
DECLARE
    v_transaction_id BIGINT;
BEGIN
    IF TG_TABLE_NAME = 'ledger_transactions' THEN
        PERFORM afrik_assert_ledger_journal_balanced(NEW.id);
        RETURN NULL;
    END IF;

    IF TG_OP = 'DELETE' THEN
        v_transaction_id := OLD.ledger_transaction_id;
        IF EXISTS (SELECT 1 FROM ledger_transactions WHERE id = v_transaction_id) THEN
            PERFORM afrik_assert_ledger_journal_balanced(v_transaction_id);
        END IF;
        RETURN NULL;
    END IF;

    PERFORM afrik_assert_ledger_journal_balanced(NEW.ledger_transaction_id);

    IF TG_OP = 'UPDATE' THEN
        IF OLD.ledger_transaction_id IS DISTINCT FROM NEW.ledger_transaction_id
           AND EXISTS (SELECT 1 FROM ledger_transactions WHERE id = OLD.ledger_transaction_id) THEN
            PERFORM afrik_assert_ledger_journal_balanced(OLD.ledger_transaction_id);
        END IF;
    END IF;

    RETURN NULL;
END;
$$;

CREATE CONSTRAINT TRIGGER ledger_transactions_balanced_check
AFTER INSERT OR UPDATE ON ledger_transactions
DEFERRABLE INITIALLY DEFERRED
FOR EACH ROW
EXECUTE FUNCTION afrik_check_ledger_journal_balance_trigger();

CREATE CONSTRAINT TRIGGER ledger_entries_balanced_check
AFTER INSERT OR UPDATE OR DELETE ON ledger_entries
DEFERRABLE INITIALLY DEFERRED
FOR EACH ROW
EXECUTE FUNCTION afrik_check_ledger_journal_balance_trigger();
SQL);

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION afrik_validate_ledger_entry_account_trigger()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
DECLARE
    v_account_asset VARCHAR(10);
    v_account_network VARCHAR(20);
    v_account_status VARCHAR(20);
    v_journal_asset VARCHAR(10);
    v_journal_network VARCHAR(20);
BEGIN
    SELECT asset, network, status
      INTO v_account_asset, v_account_network, v_account_status
      FROM ledger_accounts
     WHERE id = NEW.ledger_account_id
     FOR SHARE;

    SELECT asset, network
      INTO v_journal_asset, v_journal_network
      FROM ledger_transactions
     WHERE id = NEW.ledger_transaction_id
     FOR UPDATE;

    IF v_account_status IS DISTINCT FROM 'active'
       OR v_account_asset IS DISTINCT FROM v_journal_asset
       OR (v_account_network IS NOT NULL AND v_account_network IS DISTINCT FROM v_journal_network) THEN
        RAISE EXCEPTION 'Ledger account % is inactive or incompatible with journal %.',
            NEW.ledger_account_id, NEW.ledger_transaction_id
            USING ERRCODE = '23514', CONSTRAINT = 'ledger_entries_account_compatibility_check';
    END IF;

    RETURN NEW;
END;
$$;

CREATE TRIGGER ledger_entries_account_compatibility_insert_check
BEFORE INSERT ON ledger_entries
FOR EACH ROW
EXECUTE FUNCTION afrik_validate_ledger_entry_account_trigger();

CREATE TRIGGER ledger_entries_account_compatibility_update_check
BEFORE UPDATE OF ledger_transaction_id, ledger_account_id ON ledger_entries
FOR EACH ROW
EXECUTE FUNCTION afrik_validate_ledger_entry_account_trigger();

CREATE OR REPLACE FUNCTION afrik_prevent_used_ledger_account_identity_change_trigger()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    IF (NEW.code IS DISTINCT FROM OLD.code
        OR NEW.account_type IS DISTINCT FROM OLD.account_type
        OR NEW.asset IS DISTINCT FROM OLD.asset
        OR NEW.network IS DISTINCT FROM OLD.network)
       AND EXISTS (SELECT 1 FROM ledger_entries WHERE ledger_account_id = OLD.id) THEN
        RAISE EXCEPTION 'Ledger account identity fields are immutable after account % has entries.', OLD.id
            USING ERRCODE = '23514', CONSTRAINT = 'ledger_accounts_used_identity_immutable_check';
    END IF;

    RETURN NEW;
END;
$$;

CREATE TRIGGER ledger_accounts_used_identity_immutable_check
BEFORE UPDATE OF code, account_type, asset, network ON ledger_accounts
FOR EACH ROW
EXECUTE FUNCTION afrik_prevent_used_ledger_account_identity_change_trigger();

CREATE OR REPLACE FUNCTION afrik_prevent_used_ledger_journal_identity_change_trigger()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    IF (NEW.reference IS DISTINCT FROM OLD.reference
        OR NEW.type IS DISTINCT FROM OLD.type
        OR NEW.asset IS DISTINCT FROM OLD.asset
        OR NEW.network IS DISTINCT FROM OLD.network)
       AND EXISTS (SELECT 1 FROM ledger_entries WHERE ledger_transaction_id = OLD.id) THEN
        RAISE EXCEPTION 'Ledger journal identity fields are immutable after journal % has entries.', OLD.id
            USING ERRCODE = '23514', CONSTRAINT = 'ledger_transactions_used_identity_immutable_check';
    END IF;

    RETURN NEW;
END;
$$;

CREATE TRIGGER ledger_transactions_used_identity_immutable_check
BEFORE UPDATE OF reference, type, asset, network ON ledger_transactions
FOR EACH ROW
EXECUTE FUNCTION afrik_prevent_used_ledger_journal_identity_change_trigger();
SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS ledger_transactions_used_identity_immutable_check ON ledger_transactions;
DROP FUNCTION IF EXISTS afrik_prevent_used_ledger_journal_identity_change_trigger();

DROP TRIGGER IF EXISTS ledger_accounts_used_identity_immutable_check ON ledger_accounts;
DROP FUNCTION IF EXISTS afrik_prevent_used_ledger_account_identity_change_trigger();

DROP TRIGGER IF EXISTS ledger_entries_account_compatibility_insert_check ON ledger_entries;
DROP TRIGGER IF EXISTS ledger_entries_account_compatibility_update_check ON ledger_entries;
DROP FUNCTION IF EXISTS afrik_validate_ledger_entry_account_trigger();

DROP TRIGGER IF EXISTS ledger_entries_balanced_check ON ledger_entries;
DROP TRIGGER IF EXISTS ledger_transactions_balanced_check ON ledger_transactions;
DROP FUNCTION IF EXISTS afrik_check_ledger_journal_balance_trigger();
DROP FUNCTION IF EXISTS afrik_assert_ledger_journal_balanced(BIGINT);
SQL);

        DB::statement(<<<'SQL'
ALTER TABLE ledger_entries
    DROP CONSTRAINT IF EXISTS ledger_entries_direction_check,
    DROP CONSTRAINT IF EXISTS ledger_entries_amount_positive_check
SQL);
    }
};
