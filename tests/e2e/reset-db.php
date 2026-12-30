<?php

declare(strict_types=1);

// Safely resets ONLY database/e2e-test.sqlite to the clean Stage 5A.4 base fixture.
// Refuses any other database path, including manual-test.sqlite and MySQL.

$repoRoot = realpath(__DIR__ . '/../..');
if ($repoRoot === false) {
    fwrite(STDERR, "ERROR: Unable to resolve repository root.\n");
    exit(1);
}

$expectedDb = $repoRoot . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'e2e-test.sqlite';
$envConn = getenv('DB_CONNECTION');
$envDb = getenv('DB_DATABASE');

if ($envConn !== 'sqlite' || ! is_string($envDb) || $envDb === '') {
    fwrite(STDERR, "SAFETY ABORT: DB_CONNECTION must be 'sqlite' and DB_DATABASE must be set.\n");
    exit(1);
}

if (! file_exists($expectedDb)) {
    touch($expectedDb);
}

$realEnvDb = realpath($envDb);
$realExpectedDb = realpath($expectedDb);

if ($realEnvDb === false || $realExpectedDb === false || strcasecmp($realEnvDb, $realExpectedDb) !== 0) {
    fwrite(STDERR, "SAFETY ABORT: DB_DATABASE ({$envDb}) does not match {$expectedDb}.\n");
    exit(1);
}

if (stripos($realEnvDb, 'manual-test.sqlite') !== false) {
    fwrite(STDERR, "SAFETY ABORT: Refusing to touch manual-test.sqlite.\n");
    exit(1);
}

require $repoRoot . '/vendor/autoload.php';

$app = require $repoRoot . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$resolvedDefault = config('database.default');
$resolvedSqlite = realpath((string) config('database.connections.sqlite.database'));

if ($resolvedDefault !== 'sqlite' || $resolvedSqlite === false || strcasecmp($resolvedSqlite, $realExpectedDb) !== 0) {
    fwrite(STDERR, "SAFETY ABORT: Resolved Laravel DB mismatch.\n");
    exit(1);
}

$pdo = Illuminate\Support\Facades\DB::connection()->getPdo();
$pdo->exec('PRAGMA foreign_keys = OFF;');

$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' AND name != 'migrations'")->fetchAll(PDO::FETCH_COLUMN);
foreach ($tables as $table) {
    $pdo->exec('DELETE FROM "' . str_replace('"', '""', (string) $table) . '";');
}
$hasSeq = (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'sqlite_sequence'")->fetchColumn();
if ($hasSeq > 0) {
    $pdo->exec('DELETE FROM sqlite_sequence;');
}
$pdo->exec('PRAGMA foreign_keys = ON;');

$password = getenv('E2E_TEST_PASSWORD') ?: 'E2eTestPass!2026';

$managerUser = App\Models\User::create([
    'name' => 'E2E Manager',
    'email' => 'manager@e2e.local',
    'password' => Illuminate\Support\Facades\Hash::make($password),
]);
$leaderUser = App\Models\User::create([
    'name' => 'E2E Room Leader',
    'email' => 'leader@e2e.local',
    'password' => Illuminate\Support\Facades\Hash::make($password),
]);
$residentUser = App\Models\User::create([
    'name' => 'E2E Resident',
    'email' => 'resident@e2e.local',
    'password' => Illuminate\Support\Facades\Hash::make($password),
]);
App\Models\User::create([
    'name' => 'E2E Visitor',
    'email' => 'visitor@e2e.local',
    'password' => Illuminate\Support\Facades\Hash::make($password),
]);

$mess = App\Models\Mess::create([
    'name' => 'E2E Demo Mess',
    'address' => '1 E2E Test Road',
    'area' => 'Mirpur',
    'created_by' => $managerUser->id,
    'status' => 'active',
]);

$room101 = App\Models\Room::create(['mess_id' => $mess->id, 'name' => '101', 'capacity' => 3]);
App\Models\Room::create(['mess_id' => $mess->id, 'name' => '102', 'capacity' => 2]);

App\Models\Membership::create([
    'user_id' => $managerUser->id,
    'mess_id' => $mess->id,
    'room_id' => null,
    'role' => 'manager',
    'status' => 'active',
    'joined_at' => now()->toDateString(),
]);
App\Models\Membership::create([
    'user_id' => $leaderUser->id,
    'mess_id' => $mess->id,
    'room_id' => $room101->id,
    'role' => 'room_leader',
    'status' => 'active',
    'joined_at' => now()->toDateString(),
]);
App\Models\Membership::create([
    'user_id' => $residentUser->id,
    'mess_id' => $mess->id,
    'room_id' => $room101->id,
    'role' => 'resident',
    'status' => 'active',
    'joined_at' => now()->toDateString(),
]);

App\Models\BillingPeriod::create([
    'mess_id' => $mess->id,
    'month' => now()->month,
    'year' => now()->year,
    'status' => 'open',
]);

echo "E2E DB reset OK: {$realExpectedDb}\n";
