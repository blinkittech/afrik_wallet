
#!/usr/bin/env bash

set -Eeuo pipefail

PROJECT_ROOT="$(pwd)"
TIMESTAMP="$(date +%Y%m%d-%H%M%S)"
BUNDLE_NAME="afrik-payout-middleware-audit-${TIMESTAMP}"
WORK_DIR="/tmp/${BUNDLE_NAME}"
OUTPUT_DIR="$HOME"
OUTPUT_FILE="${OUTPUT_DIR}/${BUNDLE_NAME}.zip"

mkdir -p "$WORK_DIR"

echo "Collecting AFRIK payout middleware source..."
echo "Project: $PROJECT_ROOT"

# ---------------------------------------------------------
# Helpers
# ---------------------------------------------------------

add_file() {
    local file="$1"

    if [[ -f "$PROJECT_ROOT/$file" ]]; then
        mkdir -p "$WORK_DIR/$(dirname "$file")"
        cp -p "$PROJECT_ROOT/$file" "$WORK_DIR/$file"
    fi
}

add_tree() {
    local dir="$1"

    if [[ -d "$PROJECT_ROOT/$dir" ]]; then
        mkdir -p "$WORK_DIR/$dir"

        find "$PROJECT_ROOT/$dir" \
            -type f \
            ! -path '*/vendor/*' \
            ! -path '*/node_modules/*' \
            ! -path '*/.git/*' \
            -print0 |
        while IFS= read -r -d '' file; do
            relative="${file#"$PROJECT_ROOT"/}"
            mkdir -p "$WORK_DIR/$(dirname "$relative")"
            cp -p "$file" "$WORK_DIR/$relative"
        done
    fi
}

# ---------------------------------------------------------
# 1. Main payout middleware
# ---------------------------------------------------------

add_tree "app/Middleware/Payments/Payouts"
add_tree "app/Middleware/Providers"
add_tree "app/Middleware/Contracts/Providers"
add_tree "app/Middleware/Contracts/Payments"

# ---------------------------------------------------------
# 2. Bitcoin payout services
# ---------------------------------------------------------

add_tree "app/Services/Bitcoin"

# Include all matching payout-related files.
find app/Services -type f \
    \( -iname '*MobileMoney*' -o -iname '*Payout*' -o -iname '*Fiat*' \) \
    ! -path '*/vendor/*' \
    -print0 2>/dev/null |
while IFS= read -r -d '' file; do
    relative="${file#"$PROJECT_ROOT"/}"
    mkdir -p "$WORK_DIR/$(dirname "$relative")"
    cp -p "$file" "$WORK_DIR/$relative"
done

# ---------------------------------------------------------
# 3. Lightning funding and reconciliation
# ---------------------------------------------------------

add_file "app/Services/Lightning/LightningMobileMoneyFundingService.php"
add_tree "app/Services/Lightning"

# ---------------------------------------------------------
# 4. Payout models
# ---------------------------------------------------------

add_file "app/Models/BtcMobileMoneyPayout.php"
add_file "app/Models/PayoutProviderConfiguration.php"

# Include related models.
add_tree "app/Models"

# ---------------------------------------------------------
# 5. Database migrations
# ---------------------------------------------------------

add_tree "database/migrations"

# ---------------------------------------------------------
# 6. Configuration
# ---------------------------------------------------------

add_file "config/services.php"
add_file "config/middleware.php"
add_file "config/bitcoin.php"
add_file "config/limits.php"
add_file "config/ledger.php"
add_file "config/queue.php"
add_file "config/database.php"

# Only include the example environment file.
add_file ".env.example"

# NEVER copy .env, credentials, private keys or certificates.

# ---------------------------------------------------------
# 7. API routes and controllers
# ---------------------------------------------------------

add_file "routes/api.php"
add_file "routes/web.php"

add_tree "app/Http/Controllers/Api/V1"
add_tree "app/Http/Requests"

# ---------------------------------------------------------
# 8. Jobs, commands, events and listeners
# ---------------------------------------------------------

add_tree "app/Jobs"
add_tree "app/Console/Commands"
add_tree "app/Events"
add_tree "app/Listeners"

# ---------------------------------------------------------
# 9. Relevant tests
# ---------------------------------------------------------

mkdir -p "$WORK_DIR/tests"

find tests -type f -name '*.php' \
    \( \
        -iname '*MobileMoney*' -o \
        -iname '*Payout*' -o \
        -iname '*Provider*' -o \
        -iname '*Lightning*' -o \
        -iname '*Compliance*' -o \
        -iname '*Limit*' -o \
        -iname '*Middleware*' -o \
        -iname '*Settlement*' \
    \) \
    ! -path '*/vendor/*' \
    -print0 |
while IFS= read -r -d '' file; do
    relative="${file#"$PROJECT_ROOT"/}"
    mkdir -p "$WORK_DIR/$(dirname "$relative")"
    cp -p "$file" "$WORK_DIR/$relative"
done

# ---------------------------------------------------------
# 10. Provider, limit and corridor references
# ---------------------------------------------------------

mkdir -p "$WORK_DIR/audit"

grep -RInE \
    "PayoutProvider|PayoutExecutionOrchestrator|default_provider|supporting\\(|countries\\(\\)|currencies\\(\\)|operators\\(\\)" \
    app config database/migrations \
    --include='*.php' \
    --exclude-dir=vendor \
    > "$WORK_DIR/audit/provider-routing-references.txt" 2>/dev/null || true

grep -RInE \
    "limit|daily|monthly|compliance|kyc|reservation|available_balance|minimum|maximum|threshold|velocity" \
    app/Middleware app/Services config database/migrations \
    --include='*.php' \
    --exclude-dir=vendor \
    > "$WORK_DIR/audit/limits-compliance-references.txt" 2>/dev/null || true

grep -RInE \
    "gross_xaf|payout_xaf|provider_fee_xaf|platform_fee_xaf|usd_xaf|XAF|237|CM" \
    app/Middleware app/Services app/Models config database/migrations \
    --include='*.php' \
    --exclude-dir=vendor \
    > "$WORK_DIR/audit/cameroon-xaf-references.txt" 2>/dev/null || true

grep -RInE \
    "env\\(|config\\(['\"]services\\.|config\\(['\"]middleware\\.|config\\(['\"]bitcoin\\." \
    app/Middleware app/Services config \
    --include='*.php' \
    --exclude-dir=vendor \
    > "$WORK_DIR/audit/environment-configuration-references.txt" 2>/dev/null || true

# ---------------------------------------------------------
# 11. Environment variable names, never values
# ---------------------------------------------------------

grep -RhoE \
    "env\\(['\"][A-Z0-9_]+" \
    config app/Middleware app/Services \
    --include='*.php' \
    --exclude-dir=vendor 2>/dev/null |
sed -E "s/env\\(['\"]//" |
sort -u \
    > "$WORK_DIR/audit/environment-variable-names.txt" || true

# ---------------------------------------------------------
# 12. Project metadata
# ---------------------------------------------------------

add_file "composer.json"
add_file "composer.lock"
add_file "phpunit.xml"
add_file "README.md"

git status --short > "$WORK_DIR/audit/git-status.txt" 2>&1 || true
git diff --stat > "$WORK_DIR/audit/git-diff-stat.txt" 2>&1 || true
git diff --check > "$WORK_DIR/audit/git-diff-check.txt" 2>&1 || true

# ---------------------------------------------------------
# 13. Routes, without executing application writes
# ---------------------------------------------------------

if [[ -f artisan ]]; then
    php artisan route:list --path=api --except-vendor \
        > "$WORK_DIR/audit/api-routes.txt" 2>&1 || true
fi

# ---------------------------------------------------------
# 14. File inventory
# ---------------------------------------------------------

find "$WORK_DIR" -type f -printf '%P\n' |
sort > "$WORK_DIR/audit/file-inventory.txt"

# ---------------------------------------------------------
# 15. Build archive
# ---------------------------------------------------------

cd /tmp

if command -v zip >/dev/null 2>&1; then
    zip -qr "$OUTPUT_FILE" "$BUNDLE_NAME"
else
    tar -czf "${OUTPUT_FILE%.zip}.tar.gz" "$BUNDLE_NAME"
    OUTPUT_FILE="${OUTPUT_FILE%.zip}.tar.gz"
fi

echo
echo "=============================================="
echo "AFRIK PAYOUT AUDIT BUNDLE CREATED"
echo "=============================================="
echo "Output: $OUTPUT_FILE"
echo "Size:"
du -h "$OUTPUT_FILE"
echo
echo "No .env file or private credentials were copied."
echo "No migrations or financial operations were executed."
echo "=============================================="

rm -rf "$WORK_DIR"
