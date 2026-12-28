<?php

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing' || ! preg_match('/^request_race_[a-f0-9]{16}$/D', $argv[1] ?? '')) {
    exit(1);
}

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
[, $schema, $id] = $argv;
if (! $app->environment('testing') || DB::getDriverName() !== 'pgsql' || ! str_ends_with(DB::scalar('select current_database()'), '_test')) {
    exit(1);
}
DB::statement("set search_path to {$schema}");
if (DB::scalar('select current_schema()') !== $schema) {
    exit(1);
}
DB::statement("set lock_timeout = '15s'");
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
if (isset($input['frozenAt'])) {
    Carbon::setTestNow($input['frozenAt']);
}
$actor = User::findOrFail($id);
auth('sanctum')->setUser($actor);
$json = ($input['headers']['Content-Type'] ?? null) === 'application/json';
$files = [];
if ($input['path'] === '/api/v1/settings/company/logo') {
    Storage::set('public', Storage::fake($schema));
    if ($input['method'] === 'POST') {
        $files['logo'] = UploadedFile::fake()->image('logo.png', 128, 128);
    }
}
$request = Request::create($input['path'], $input['method'], $json ? [] : $input['body'],
    files: $files,
    server: ['HTTP_ACCEPT' => 'application/json'] + ($json ? ['CONTENT_TYPE' => 'application/json'] : []),
    content: $json ? json_encode($input['body'], JSON_THROW_ON_ERROR) : null);
$identity = ['X-Actor-ID' => (string) $id];
if ($actor->company_id !== null) {
    $identity['X-Company-ID'] = $actor->company_id;
}
$request->headers->add($identity + $input['headers']);
echo DB::scalar('select pg_backend_pid()')."\n";
flush();
$response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);
echo json_encode(['status' => $response->getStatusCode(), 'json' => json_decode($response->getContent(), true)], JSON_THROW_ON_ERROR);
