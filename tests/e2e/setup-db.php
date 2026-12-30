<?php

declare(strict_types=1);

// Isolated E2E fixture setup for Stage 5A.4.
// Strictly refuses to run against any database other than database/e2e-test.sqlite.

$repoRoot = realpath(__DIR__ . '/../..');
if ($repoRoot === false) {
    fwrite(STDERR, "ERROR: Unable to resolve repository root.\n");
    exit(1);
}

$expectedDb = $repoRoot . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'e2e-test.sqlite';
$envConn = getenv('DB_CONNECTION');
$envDb = getenv('DB_DATABASE');

if ($envConn !== 'sqlite') {
    fwrite(STDERR, "SAFETY ABORT: DB_CONNECTION must be 'sqlite' (got: " . var_export($envConn, true) . ").\n");
    exit(1);
}

if (! is_string($envDb) || $envDb === '') {
    fwrite(STDERR, "SAFETY ABORT: DB_DATABASE is not set.\n");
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

// Re-verify resolved Laravel config after bootstrap before any write.
$resolvedDefault = config('database.default');
$resolvedSqlite = realpath((string) config('database.connections.sqlite.database'));

if ($resolvedDefault !== 'sqlite' || $resolvedSqlite === false || strcasecmp($resolvedSqlite, $realExpectedDb) !== 0) {
    fwrite(STDERR, "SAFETY ABORT: Resolved Laravel DB ({$resolvedDefault}: {$resolvedSqlite}) does not match {$realExpectedDb}.\n");
    exit(1);
}

echo "Verified isolated E2E DB: {$resolvedDefault} -> {$resolvedSqlite}\n";

$exitCode = Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
echo Illuminate\Support\Facades\Artisan::output();
if ($exitCode !== 0) {
    fwrite(STDERR, "ERROR: E2E migration failed with exit code {$exitCode}.\n");
    exit($exitCode);
}

$password = getenv('E2E_TEST_PASSWORD') ?: 'E2eTestPass!2026';

$managerUser = App\Models\User::firstOrCreate(
    ['email' => 'manager@e2e.local'],
    ['name' => 'E2E Manager', 'password' => Illuminate\Support\Facades\Hash::make($password)]
);
$leaderUser = App\Models\User::firstOrCreate(
    ['email' => 'leader@e2e.local'],
    ['name' => 'E2E Room Leader', 'password' => Illuminate\Support\Facades\Hash::make($password)]
);
$residentUser = App\Models\User::firstOrCreate(
    ['email' => 'resident@e2e.local'],
    ['name' => 'E2E Resident', 'password' => Illuminate\Support\Facades\Hash::make($password)]
);
$visitorUser = App\Models\User::firstOrCreate(
    ['email' => 'visitor@e2e.local'],
    ['name' => 'E2E Visitor', 'password' => Illuminate\Support\Facades\Hash::make($password)]
);

$mess = App\Models\Mess::firstOrCreate(
    ['name' => 'E2E Demo Mess', 'created_by' => $managerUser->id],
    ['address' => '1 E2E Test Road', 'area' => 'Mirpur', 'status' => 'active']
);

$room101 = App\Models\Room::firstOrCreate(
    ['mess_id' => $mess->id, 'name' => '101'],
    ['capacity' => 3]
);
$room102 = App\Models\Room::firstOrCreate(
    ['mess_id' => $mess->id, 'name' => '102'],
    ['capacity' => 2]
);

App\Models\Membership::firstOrCreate(
    ['user_id' => $managerUser->id, 'mess_id' => $mess->id],
    ['room_id' => null, 'role' => 'manager', 'status' => 'active', 'joined_at' => now()->toDateString()]
);
App\Models\Membership::firstOrCreate(
    ['user_id' => $leaderUser->id, 'mess_id' => $mess->id],
    ['room_id' => $room101->id, 'role' => 'room_leader', 'status' => 'active', 'joined_at' => now()->toDateString()]
);
App\Models\Membership::firstOrCreate(
    ['user_id' => $residentUser->id, 'mess_id' => $mess->id],
    ['room_id' => $room101->id, 'role' => 'resident', 'status' => 'active', 'joined_at' => now()->toDateString()]
);

App\Models\BillingPeriod::firstOrCreate(
    ['mess_id' => $mess->id, 'month' => now()->month, 'year' => now()->year],
    ['status' => 'open']
);

echo sprintf(
    "E2E seed complete: users=%d, messes=%d, rooms=%d, memberships=%d, billing_periods=%d (visitor_id=%d has no mess)\n",
    App\Models\User::count(),
    App\Models\Mess::count(),
    App\Models\Room::count(),
    App\Models\Membership::count(),
    App\Models\BillingPeriod::count(),
    $visitorUser->id
);
