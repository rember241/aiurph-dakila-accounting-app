<?php

namespace Tests\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/** Committed fixtures in a temporary schema, isolated from RefreshDatabase. */
trait InterleavesPostgresRequests
{
    private string $raceSchema;

    protected function startPostgresRace(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires two PostgreSQL connections.');
        }
        $this->assertTrue(app()->environment('testing'));
        $this->assertStringEndsWith('_test', DB::scalar('select current_database()'));
        $this->assertSame('read committed', DB::scalar('show transaction_isolation'));
        $this->raceSchema = 'request_race_'.bin2hex(random_bytes(8));
        DB::statement("create schema {$this->raceSchema}");
        $this->beforeApplicationDestroyed(function () {
            DB::rollBack(0);
            DB::statement("drop schema {$this->raceSchema} cascade");
        });
        DB::statement("set search_path to {$this->raceSchema}");
        $this->assertSame($this->raceSchema, DB::scalar('select current_schema()'));
        DB::statement("set lock_timeout = '15s'");
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
    }

    /**
     * Run a second real API request while $first holds a lock. Don't allow the
     * first transaction to commit until PostgreSQL confirms the second is waiting.
     */
    protected function requestWaitingFor(
        User $actor,
        string $method,
        string $path,
        array $body,
        array $headers,
        string $table,
        callable $first,
        ?callable $beforeCommit = null,
        ?string $frozenAt = null,
    ): array {
        $worker = new Process([PHP_BINARY, __DIR__.'/request-worker.php', $this->raceSchema, (string) $actor->id],
            base_path(), [
                'APP_ENV' => 'testing', 'DB_URL' => '', 'DB_CONNECTION' => 'pgsql',
                'DB_DATABASE' => DB::getDatabaseName(), 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array',
                'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
            ]
        );
        $worker->setInput(json_encode(compact('method', 'path', 'body', 'headers', 'frozenAt'), JSON_THROW_ON_ERROR));
        $worker->setTimeout(25);
        try {
            DB::transaction(function () use ($first, $worker, $table, $beforeCommit) {
                $first();
                $worker->start();
                $worker->waitUntil(fn ($type, $data) => $type === Process::OUT && str_contains($data, "\n"));
                $pid = (int) $worker->getOutput();
                $this->assertGreaterThan(0, $pid, $worker->getErrorOutput());
                $deadline = microtime(true) + 10;
                while (! DB::scalar('select pg_backend_pid() = any(pg_blocking_pids(?))', [$pid])) {
                    if (! $worker->isRunning() || microtime(true) >= $deadline) {
                        $this->fail('Expected a PostgreSQL lock wait: '.$worker->getOutput().$worker->getErrorOutput());
                    }
                    usleep(10000);
                }
                $sql = DB::scalar('select query from pg_stat_activity where pid = ?', [$pid]);
                $this->assertStringContainsString('"'.$table.'"', $sql);
                if ($beforeCommit) {
                    $beforeCommit();
                }
            });
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());

            return json_decode(explode("\n", $worker->getOutput(), 2)[1], true, flags: JSON_THROW_ON_ERROR);
        } finally {
            $worker->stop(0);
        }
    }
}
