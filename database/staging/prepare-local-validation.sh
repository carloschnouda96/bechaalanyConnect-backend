#!/bin/bash
# Builds an isolated LOCAL copy to validate changes on, without touching your normal
# dev database and without any way to reach a real supplier or a real inbox.
#
#   bash database/staging/prepare-local-validation.sh
#
# Creates:  database  bconnect_staging_local   (a scrubbed copy, rebuilt on every run)
#           file      .env.validate            (no supplier credentials, mail to the log)
# Uses:     the DB host/user/password and Google values from your .env (which is only read).
set -euo pipefail
cd "$(dirname "$0")/../.."

COPY=bconnect_staging_local
PHP="$HOME/Library/Application Support/Herd/bin/php83"
[ -x "$PHP" ] || PHP=php

val() { grep -E "^$1=" .env | head -1 | cut -d= -f2- | sed -E "s/^[\"']//; s/[\"']$//" || true; }

SRC=$(val DB_DATABASE); HOST=$(val DB_HOST); PORT=$(val DB_PORT); USER_=$(val DB_USERNAME)
export MYSQL_PWD="$(val DB_PASSWORD)"
CONN=(-h"$HOST" -P"${PORT:-3306}" -u"$USER_")

case "$HOST" in 127.0.0.1|localhost) ;; *) echo "Refusing: DB_HOST in .env is not this machine ($HOST)."; exit 1;; esac
[ "$SRC" != "$COPY" ] || { echo "Refusing: .env already points at $COPY."; exit 1; }

printf 'Choose a password for the two test customers (8+ characters, letters and numbers): '
read -rs TEST_PASSWORD; echo
[[ ${#TEST_PASSWORD} -ge 8 && "$TEST_PASSWORD" =~ [A-Za-z] && "$TEST_PASSWORD" =~ [0-9] ]] || { echo "Too weak."; exit 1; }

echo "1/5 Copying $SRC into $COPY"
mysql "${CONN[@]}" -e "DROP DATABASE IF EXISTS $COPY; CREATE DATABASE $COPY CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysqldump "${CONN[@]}" --single-transaction "$SRC" | mysql "${CONN[@]}" "$COPY"

echo "2/5 Scrubbing it"
mysql "${CONN[@]}" "$COPY" < database/staging/scrub-production-copy.sql

echo "3/5 Writing .env.validate"
"$PHP" -d error_reporting=0 -- "$COPY" <<'PHP_'
<?php
$read = function ($k) { return preg_match('/^' . $k . '=(.*)$/m', file_get_contents('.env'), $m) ? trim($m[1]) : ''; };
$set = [
    'APP_NAME' => '"Bechaalany LOCAL VALIDATION"', 'APP_ENV' => 'validate', 'APP_DEBUG' => 'true',
    'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
    'APP_URL' => 'http://127.0.0.1:8000', 'APP_FRONT_URL' => 'http://localhost:3000',
    'CORS_ALLOWED_ORIGINS' => 'http://localhost:3000', 'SESSION_SECURE_COOKIE' => 'false',
    'SESSION_COOKIE' => 'bc_validate_session',
    'DB_HOST' => $read('DB_HOST'), 'DB_PORT' => $read('DB_PORT') ?: '3306', 'DB_DATABASE' => $argv[1],
    'DB_USERNAME' => $read('DB_USERNAME'), 'DB_PASSWORD' => $read('DB_PASSWORD'),
    'GOOGLE_CLIENT_ID' => $read('GOOGLE_CLIENT_ID'), 'GOOGLE_CLIENT_SECRET' => $read('GOOGLE_CLIENT_SECRET'),
    'INTERNAL_PROXY_SECRET' => $read('INTERNAL_PROXY_SECRET'), 'CRON_TOKEN' => bin2hex(random_bytes(16)),
    'TWO_FACTOR_ISSUER' => '"Bechaalany LOCAL"', 'CMS_2FA_ISSUER' => '"Bechaalany CMS LOCAL"',
];
$env = file_get_contents('database/staging/env.staging.example');
foreach ($set as $k => $v) {
    $env = preg_replace_callback('/^' . $k . '=.*$/m', fn () => "$k=$v", $env, 1, $n);
    if (!$n) { $env .= "$k=$v\n"; }
}
file_put_contents('.env.validate', $env);
PHP_

# Images: repoint the storage link when it is missing or leads nowhere (an old folder).
if [ ! -e public/storage ]; then rm -f public/storage; ln -s "$PWD/storage/app/public" public/storage; echo "    Repaired public/storage"; fi

export APP_ENV=validate
# A cached config would silently win over .env.validate and bring the real tokens back.
"$PHP" -d error_reporting=0 artisan config:clear >/dev/null
"$PHP" -d error_reporting=0 artisan migrate --force | tail -3

echo "4/5 Creating the test customers"
export TEST_PASSWORD
"$PHP" -d error_reporting=0 artisan tinker --execute '
use App\User; use App\CreditLedgerEntry; use App\Services\Credits\CreditLedger; use Illuminate\Support\Facades\DB;
$tier = DB::table("user_types")->min("id");
foreach ([["customer", null], ["business", $tier]] as [$name, $type]) {
    DB::transaction(function () use ($name, $type) {
        $u = new User();
        $u->forceFill(["username" => "test_" . $name, "email" => $name . "@staging.invalid", "password" => bcrypt(getenv("TEST_PASSWORD")),
            "email_verified" => 1, "verification_statuses_id" => App\Models\User::VERIFICATION_APPROVED, "user_types_id" => $type, "country" => "Lebanon", "phone_number" => 9613123456])->save();
        $u = User::where("id", $u->id)->lockForUpdate()->first();
        CreditLedger::record($u, 100, CreditLedgerEntry::REASON_ADMIN_ADJUSTMENT, null, ["reason" => "local validation"], "local-validation:" . $u->id);
    });
    echo "  " . $name . "@staging.invalid, 100 USD" . ($type ? ", business type " . $type : "") . PHP_EOL;
}'

echo "5/5 Safety check"
"$PHP" -d error_reporting=0 artisan tinker --execute '
$bad = [];
foreach (["yassen","allosharejle","swift","1xpanel","usharez","usharez-mz","umanage","bycel","topupapp"] as $k) {
    if (app(App\Services\Suppliers\SupplierRegistry::class)->get($k)?->isConfigured()) { $bad[] = $k; }
}
if (config("mail.default") !== "log") { $bad[] = "mail"; }
if (config("database.connections.mysql.database") !== "bconnect_staging_local") { $bad[] = "database"; }
echo $bad ? "UNSAFE: " . implode(", ", $bad) : "SAFE: no supplier reachable, mail goes to the log, separate database";
echo PHP_EOL;' | tee /tmp/bc-validate-check.$$
grep -q '^SAFE' /tmp/bc-validate-check.$$ || { rm -f /tmp/bc-validate-check.$$ .env.validate; echo "Stopped. Do not start the server."; exit 1; }
rm -f /tmp/bc-validate-check.$$
"$PHP" -d error_reporting=0 artisan credits:reconcile | tail -3
