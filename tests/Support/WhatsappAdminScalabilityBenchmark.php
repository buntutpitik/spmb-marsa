<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WhatsappAdminScalabilityBenchmark extends TestCase
{
    private function assertSafeBenchmarkDatabase(): void
    {
        if (! app()->environment('testing')
            || app()->configurationIsCached()
            || config('database.default') !== 'mysql'
            || config('database.connections.mysql.host') !== '127.0.0.1'
            || (string) config('database.connections.mysql.port') !== '3308'
            || config('database.connections.mysql.database') !== 'ppdb_v2_test') {
            throw new \LogicException('Unsafe benchmark database configuration.');
        }

        $db = DB::connection('mysql');

        if ($db->getDatabaseName() !== 'ppdb_v2_test'
            || $db->selectOne('SELECT DATABASE() AS db', [], false)->db !== 'ppdb_v2_test'
            || $db->transactionLevel() !== 0
            || $db->getPdo()->inTransaction()) {
            throw new \LogicException('Unsafe benchmark database runtime.');
        }
    }

    private function benchmarkCounts(): array
    {
        $counts = [];
        foreach (['users', 'schools', 'ppdb_periods', 'admission_paths', 'majors', 'registrations', 'whatsapp_logs', 'whatsapp_webhook_events'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }
        return $counts;
    }

    public function test_benchmark_transaction_safety(): void
    {
        $this->assertSafeBenchmarkDatabase();
        Http::preventStrayRequests();
        Queue::fake();
        $before = $this->benchmarkCounts();
        $db = DB::connection('mysql');
        $db->beginTransaction();
        try {
            $this->assertSame(1, $db->transactionLevel());
            $this->assertTrue($db->getPdo()->inTransaction());
        } finally {
            $db->rollBack();
        }
        $this->assertSame(0, $db->transactionLevel());
        $this->assertFalse($db->getPdo()->inTransaction());
        $this->assertSame($before, $this->benchmarkCounts());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    private function createBenchmarkFixture(int $year): array
    {
        $user = \App\Models\User::factory()->create([
            'role' => 'ADMIN',
            'is_active' => true,
        ]);
        $school = \App\Models\School::create([
            'name' => 'WA BENCHMARK SCHOOL ' . $year,
        ]);
        $period = \App\Models\PpdbPeriod::create([
            'school_id' => $school->id,
            'name' => $year . '/' . ($year + 1),
            'year_start' => $year,
            'year_end' => $year + 1,
            'status' => 'OPEN',
            'is_active' => true,
            'number_year' => $year,
        ]);
        $path = \App\Models\AdmissionPath::create([
            'period_id' => $period->id,
            'name' => 'UMUM',
            'code' => 'UMUM',
            'is_active' => true,
        ]);
        $major = \App\Models\Major::create([
            'school_id' => $school->id,
            'code' => 'BMK',
            'name' => 'BENCHMARK MAJOR',
            'is_active' => true,
        ]);
        return [$user, $period, $path, $major];
    }

    private function cr9yMnTm4NSzvG9rrwjM2ec8xZgh1cafXH8(array $fixture, int $count, int $offset = 0): array
    {
        [, $period, $path, $major] = $fixture;
        $now = now();
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $sequence = $offset + $i;
            $suffix = str_pad((string) $sequence, 6, '0', STR_PAD_LEFT);
            $rows[] = [
                'period_id' => $period->id,
                'admission_path_id' => $path->id,
                'major_id' => $major->id,
                'registration_number' => 'WA-BMK-' . $suffix,
                'nik' => '0000000000' . $suffix,
                'full_name' => 'BENCHMARK STUDENT ' . $suffix,
                'origin_school' => 'SMP BENCHMARK',
                'whatsapp' => '000000' . $suffix,
                'data_source' => 'ADMIN',
                'status' => 'REGISTERED',
                'registered_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if (count($rows) === 500 || $i === $count) {
                DB::table('registrations')->insert($rows);
                $rows = [];
            }
        }
        return DB::table('registrations')->where('period_id', $period->id)->orderBy('id')->pluck('id')->all();
    }

    public function test_benchmark_fixture_rollback(): void
    {
        $this->assertSafeBenchmarkDatabase();
        Http::preventStrayRequests();
        Queue::fake();
        $before = $this->benchmarkCounts();
        $db = DB::connection('mysql');
        $db->beginTransaction();
        try {
            $fixture = $this->createBenchmarkFixture(2090);
            $ids = $this->cr9yMnTm4NSzvG9rrwjM2ec8xZgh1cafXH8($fixture, 200);
            $this->assertCount(200, $ids);
            $this->assertCount(200, array_unique($ids));
            $during = $this->benchmarkCounts();
            foreach (['users', 'schools', 'ppdb_periods', 'admission_paths', 'majors'] as $table) {
                $this->assertSame($before[$table] + 1, $during[$table]);
            }
            $this->assertSame($before['registrations'] + 200, $during['registrations']);
            $this->assertSame($before['whatsapp_logs'], $during['whatsapp_logs']);
            $this->assertSame($before['whatsapp_webhook_events'], $during['whatsapp_webhook_events']);
            $this->assertSame(1, $db->transactionLevel());
        } finally {
            $db->rollBack();
        }
        $this->assertSame(0, $db->transactionLevel());
        $this->assertFalse($db->getPdo()->inTransaction());
        $this->assertSame($before, $this->benchmarkCounts());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    private const STATUS_DISTRIBUTION = [
        'WAITING' => 5,
        'PROCESSING' => 1,
        'ACCEPTED' => 10,
        'SENT' => 10,
        'DELIVERED' => 25,
        'READ' => 35,
        'DELIVERY_FAILED' => 3,
        'RETRYABLE_FAILURE' => 2,
        'OUTBOUND_FAILED' => 2,
        'VERIFY' => 2,
        'FAKE_SUCCESS' => 3,
        'UNKNOWN' => 2,
    ];

    private function createBenchmarkLogs(array $registrationIds): array
    {
        $types = ['registration_success', 'registration_accepted', 'reenrollment_first_payment', 'reenrollment_payment_received', 'reenrollment_payment_paid_off'];
        $codes = [];
        foreach (self::STATUS_DISTRIBUTION as $code => $weight) {
            $codes = array_merge($codes, array_fill(0, $weight, $code));
        }
        $expected = array_fill_keys(array_keys(self::STATUS_DISTRIBUTION), 0);
        $now = now();
        $started = $now->copy()->subMinute();
        $rows = [];
        $sequence = 0;
        foreach ($registrationIds as $registrationId) {
            foreach ($types as $type) {
                $code = $codes[($sequence * 37) % 100];
                $sequence++;
                $expected[$code]++;
                $row = [
                    'registration_id' => $registrationId,
                    'provider' => 'META_CLOUD',
                    'phone' => '000000' . str_pad((string) ($registrationId % 1000000), 6, '0', STR_PAD_LEFT),
                    'message_type' => $type,
                    'message' => 'Synthetic WhatsApp benchmark message.',
                    'status' => 'PENDING',
                    'attempt_count' => 0,
                    'provider_message_id' => null,
                    'outbound_state' => null,
                    'outbound_started_at' => null,
                    'outbound_retryable' => null,
                    'delivery_status' => null,
                    'sent_at' => null,
                    'failed_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if (in_array($code, ['ACCEPTED', 'SENT', 'DELIVERED', 'READ', 'DELIVERY_FAILED'], true)) {
                    $row['status'] = 'SUCCESS';
                    $row['attempt_count'] = 1;
                    $row['provider_message_id'] = 'wamid.benchmark.' . $registrationId . '.' . $type;
                    $row['outbound_state'] = 'CONFIRMED';
                    $row['outbound_started_at'] = $started;
                    $row['outbound_retryable'] = false;
                    $row['delivery_status'] = $code === 'DELIVERY_FAILED' ? 'FAILED' : $code;
                    $row['sent_at'] = $now;
                } elseif (in_array($code, ['PROCESSING', 'RETRYABLE_FAILURE', 'OUTBOUND_FAILED', 'VERIFY'], true)) {
                    $row['attempt_count'] = 1;
                    $row['outbound_started_at'] = $started;
                    $row['outbound_retryable'] = $code === 'RETRYABLE_FAILURE';
                    $row['outbound_state'] = match ($code) {
                        'PROCESSING' => 'IN_FLIGHT',
                        'RETRYABLE_FAILURE' => 'RETRYABLE_FAILURE',
                        'OUTBOUND_FAILED' => 'PERMANENT_FAILURE',
                        default => 'UNCERTAIN',
                    };
                    if ($code !== 'PROCESSING') {
                        $row['status'] = 'FAILED';
                        $row['failed_at'] = $now;
                    }
                } elseif ($code === 'FAKE_SUCCESS') {
                    $row['provider'] = 'FAKE';
                    $row['status'] = 'SUCCESS';
                    $row['attempt_count'] = 1;
                    $row['provider_message_id'] = 'fake-message-id';
                    $row['sent_at'] = $now;
                } elseif ($code === 'UNKNOWN') {
                    $row['status'] = 'SUCCESS';
                    $row['attempt_count'] = 1;
                }
                $rows[] = $row;
                if (count($rows) === 500) {
                    DB::table('whatsapp_logs')->insert($rows);
                    $rows = [];
                }
            }
        }
        if ($rows !== []) {
            DB::table('whatsapp_logs')->insert($rows);
        }
        return $expected;
    }

    public function test_benchmark_log_distribution(): void
    {
        $this->assertSafeBenchmarkDatabase();
        Http::preventStrayRequests();
        Queue::fake();
        $this->freezeTime();
        $before = $this->benchmarkCounts();
        $db = DB::connection('mysql');
        $db->beginTransaction();
        try {
            $fixture = $this->createBenchmarkFixture(2090);
            $ids = $this->cr9yMnTm4NSzvG9rrwjM2ec8xZgh1cafXH8($fixture, 200);
            $expected = $this->createBenchmarkLogs($ids);
            $this->assertCount(200, $ids);
            $this->assertCount(12, $expected);
            $this->assertSame(1000, array_sum($expected));
            $actual = array_fill_keys(array_keys(self::STATUS_DISTRIBUTION), 0);
            $resolver = app(\App\Services\WhatsappDisplayStatusService::class);
            $referenceNow = now();
            foreach (\App\Models\WhatsappLog::query()->whereIn('registration_id', $ids)->lazyById(500) as $log) {
                $code = $resolver->resolve($log, $referenceNow);
                $this->assertArrayHasKey($code, $actual);
                $actual[$code]++;
            }
            foreach (self::STATUS_DISTRIBUTION as $code => $weight) {
                $this->assertSame($weight * 10, $expected[$code], $code);
                $this->assertSame($expected[$code], $actual[$code], $code);
                fwrite(STDOUT, PHP_EOL . $code . ': ' . $actual[$code]);
            }
            $groups = DB::table('whatsapp_logs')->whereIn('registration_id', $ids)->selectRaw('registration_id, COUNT(*) AS total, COUNT(DISTINCT message_type) AS types')->groupBy('registration_id')->get();
            $this->assertCount(200, $groups);
            foreach ($groups as $group) {
                $this->assertSame(5, (int) $group->total);
                $this->assertSame(5, (int) $group->types);
            }
            $during = $this->benchmarkCounts();
            $this->assertSame($before['registrations'] + 200, $during['registrations']);
            $this->assertSame($before['whatsapp_logs'] + 1000, $during['whatsapp_logs']);
            $this->assertSame($before['whatsapp_webhook_events'], $during['whatsapp_webhook_events']);
            $this->assertSame(1, $db->transactionLevel());
        } finally {
            $db->rollBack();
            $this->travelBack();
        }
        $this->assertSame(0, $db->transactionLevel());
        $this->assertFalse($db->getPdo()->inTransaction());
        $this->assertSame($before, $this->benchmarkCounts());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
        fwrite(STDOUT, PHP_EOL . 'DISTRIBUTION AND ROLLBACK VERIFIED' . PHP_EOL);
    }

    private function measureBenchmarkRequest(array $parameters): array
    {
        $db = DB::connection('mysql');
        $db->disableQueryLog();
        $db->flushQueryLog();
        gc_collect_cycles();
        $memoryBefore = memory_get_usage(false);
        memory_reset_peak_usage();
        $db->enableQueryLog();
        $started = hrtime(true);
        try {
            $response = $this->get(route('admin.whatsapp-logs.index', $parameters));
            $elapsed = (hrtime(true) - $started) / 1000000;
            $memoryAfter = memory_get_usage(false);
            $peakMemory = memory_get_peak_usage(false);
            $queries = $db->getQueryLog();
        } finally {
            $db->disableQueryLog();
            $db->flushQueryLog();
        }
        $response->assertOk();
        if (getenv('WA_BENCHMARK_PROFILE') === '1') {
            $ranked = $queries;
            usort($ranked, fn ($a, $b) => $b['time'] <=> $a['time']);
            foreach (array_slice($ranked, 0, 5) as $query) {
                fwrite(STDOUT, PHP_EOL . 'PROFILE ' . json_encode([
                    'sql_ms' => $query['time'],
                    'sql' => substr($query['query'], 0, 2000),
                    'sql_bytes' => strlen($query['query']),
                    'binding_count' => count($query['bindings']),
                ]) . PHP_EOL);
            }
        }
        $sqlTime = 0.0;
        $maxSqlBytes = 0;
        foreach ($queries as $query) {
            $sqlTime += (float) $query['time'];
            $maxSqlBytes = max($maxSqlBytes, strlen($query['query']));
        }
        $metrics = [
            'request_ms' => round($elapsed, 3),
            'query_count' => count($queries),
            'sql_ms' => round($sqlTime, 3),
            'max_sql_bytes' => $maxSqlBytes,
            'memory_before_bytes' => $memoryBefore,
            'memory_after_bytes' => $memoryAfter,
            'peak_memory_bytes' => $peakMemory,
            'peak_delta_bytes' => max(0, $peakMemory - $memoryBefore),
            'response_bytes' => strlen($response->getContent()),
        ];
        return [$response, $metrics];
    }

    public function test_benchmark_request_measurement(): void
    {
        $this->assertSafeBenchmarkDatabase();
        Http::preventStrayRequests();
        Queue::fake();
        $this->freezeTime();
        $before = $this->benchmarkCounts();
        $db = DB::connection('mysql');
        $db->beginTransaction();
        try {
            $fixture = $this->createBenchmarkFixture(2090);
            $ids = $this->cr9yMnTm4NSzvG9rrwjM2ec8xZgh1cafXH8($fixture, 200);
            $expected = $this->createBenchmarkLogs($ids);
            [$user, $period] = $fixture;
            $this->actingAs($user);
            $scenarios = [
                'BM01' => [[], 1000, null],
                'BM02' => [['display_status' => 'READ'], 350, 'READ'],
                'BM03' => [['display_status' => 'PROCESSING'], 10, 'PROCESSING'],
            ];
            foreach ($scenarios as $name => [$filters, $total, $code]) {
                [$response, $metrics] = $this->measureBenchmarkRequest(array_merge(['period_id' => $period->id], $filters));
                $this->assertSame($expected, $response->viewData('displaySummary'));
                $logs = $response->viewData('logs');
                $this->assertSame($total, $logs->total());
                $this->assertSame(min(15, $total), $logs->count());
                $this->assertGreaterThan(0, $metrics['request_ms']);
                $this->assertGreaterThan(0, $metrics['query_count']);
                $this->assertGreaterThan(0, $metrics['max_sql_bytes']);
                $this->assertGreaterThan(0, $metrics['response_bytes']);
                $this->assertGreaterThanOrEqual(0, $metrics['peak_delta_bytes']);
                if ($code !== null) {
                    foreach ($logs as $log) {
                        $this->assertSame($code, $response->viewData('displayStatusById')[$log->id]);
                    }
                }
                fwrite(STDOUT, PHP_EOL . $name . ' ' . json_encode($metrics) . PHP_EOL);
                unset($response, $logs, $metrics);
            }
            $this->assertSame(1, $db->transactionLevel());
        } finally {
            $db->rollBack();
            $this->travelBack();
        }
        $this->assertSame(0, $db->transactionLevel());
        $this->assertFalse($db->getPdo()->inTransaction());
        $this->assertSame($before, $this->benchmarkCounts());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
        fwrite(STDOUT, PHP_EOL . 'REQUEST MEASUREMENT VERIFIED' . PHP_EOL);
    }

    public function test_benchmark_dataset_isolation(): void
    {
        $this->assertSafeBenchmarkDatabase();
        Http::preventStrayRequests();
        Queue::fake();
        $this->freezeTime();
        $before = $this->benchmarkCounts();
        $db = DB::connection('mysql');
        $db->beginTransaction();
        try {
            $fixture = $this->createBenchmarkFixture(2090);
            $ids = $this->cr9yMnTm4NSzvG9rrwjM2ec8xZgh1cafXH8($fixture, 200);
            $expected = $this->createBenchmarkLogs($ids);
            $other = $this->createBenchmarkFixture(2091);
            $otherIds = $this->cr9yMnTm4NSzvG9rrwjM2ec8xZgh1cafXH8($other, 20, 200);
            $otherExpected = $this->createBenchmarkLogs($otherIds);
            $now = now();
            $orphans = [];
            for ($i = 1; $i <= 20; $i++) {
                $orphans[] = [
                    'registration_id' => null,
                    'provider' => 'FAKE',
                    'phone' => '000000000000',
                    'message_type' => 'registration_success',
                    'message' => 'Synthetic orphan benchmark log.',
                    'status' => 'SUCCESS',
                    'attempt_count' => 1,
                    'provider_message_id' => 'fake-message-id',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            DB::table('whatsapp_logs')->insert($orphans);
            [$user, $period] = $fixture;
            [, $otherPeriod] = $other;
            $this->actingAs($user);
            foreach ([[$period, $expected, 1000], [$otherPeriod, $otherExpected, 100]] as [$selected, $summary, $total]) {
                [$response, $metrics] = $this->measureBenchmarkRequest(['period_id' => $selected->id]);
                $this->assertSame($summary, $response->viewData('displaySummary'));
                $logs = $response->viewData('logs');
                $this->assertSame($total, $logs->total());
                $this->assertSame(15, $logs->count());
                foreach ($logs as $log) {
                    $this->assertNotNull($log->registration_id);
                    $this->assertSame($selected->id, $log->registration->period_id);
                }
                fwrite(STDOUT, PHP_EOL . 'PERIOD ' . $selected->id . ': ' . $total . ' LOGS VERIFIED' . PHP_EOL);
            }
            $during = $this->benchmarkCounts();
            $this->assertSame($before['registrations'] + 220, $during['registrations']);
            $this->assertSame($before['whatsapp_logs'] + 1120, $during['whatsapp_logs']);
            $this->assertSame(1, $db->transactionLevel());
        } finally {
            $db->rollBack();
            $this->travelBack();
        }
        $this->assertSame(0, $db->transactionLevel());
        $this->assertFalse($db->getPdo()->inTransaction());
        $this->assertSame($before, $this->benchmarkCounts());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
        fwrite(STDOUT, PHP_EOL . 'DATASET ISOLATION AND ROLLBACK VERIFIED' . PHP_EOL);
    }

    private function runScaleBenchmark(int $size): void
    {
        $this->assertSafeBenchmarkDatabase();
        Http::preventStrayRequests();
        Queue::fake();
        $this->freezeTime();
        $before = $this->benchmarkCounts();
        $db = DB::connection('mysql');
        $db->beginTransaction();
        try {
            $fixture = $this->createBenchmarkFixture(2090);
            $ids = $this->cr9yMnTm4NSzvG9rrwjM2ec8xZgh1cafXH8($fixture, intdiv($size, 5));
            $expected = $this->createBenchmarkLogs($ids);
            $other = $this->createBenchmarkFixture(2091);
            $otherIds = $this->cr9yMnTm4NSzvG9rrwjM2ec8xZgh1cafXH8($other, 20, intdiv($size, 5));
            $this->createBenchmarkLogs($otherIds);
            $now = now();
            DB::table('whatsapp_logs')->insert(array_fill(0, 20, [
                'registration_id' => null,
                'provider' => 'FAKE',
                'phone' => '000000000000',
                'message_type' => 'registration_success',
                'message' => 'Synthetic orphan benchmark log.',
                'status' => 'SUCCESS',
                'attempt_count' => 1,
                'provider_message_id' => 'fake-message-id',
                'created_at' => $now,
                'updated_at' => $now,
            ]));
            $this->assertSame($size, array_sum($expected));
            foreach (self::STATUS_DISTRIBUTION as $code => $weight) {
                $this->assertSame(intdiv($size * $weight, 100), $expected[$code]);
            }
            $this->assertSame($before['whatsapp_logs'] + $size + 120, DB::table('whatsapp_logs')->count());
            [$user, $period] = $fixture;
            $this->actingAs($user);
            if (getenv('WA_BENCHMARK_EXPLAIN') === '1' && $size === 10000) {
                $this->profileExecutionPlans($period->id);
            }
            $scenarios = [
                'BM01' => [[], $size, null],
                'BM02' => [['display_status' => 'READ'], $expected['READ'], 'READ'],
                'BM03' => [['display_status' => 'PROCESSING'], $expected['PROCESSING'], 'PROCESSING'],
            ];
            foreach ($scenarios as $name => [$filters, $total, $code]) {
                $samples = [];
                for ($run = 0; $run <= 3; $run++) {
                    [$response, $metrics] = $this->measureBenchmarkRequest(array_merge(['period_id' => $period->id], $filters));
                    $this->assertSame($expected, $response->viewData('displaySummary'));
                    $logs = $response->viewData('logs');
                    $this->assertSame($total, $logs->total());
                    $this->assertSame(min(15, $total), $logs->count());
                    foreach ($logs as $log) {
                        $this->assertSame($period->id, $log->registration->period_id);
                        if ($code !== null) {
                            $this->assertSame($code, $response->viewData('displayStatusById')[$log->id]);
                        }
                    }
                    if ($run > 0) {
                        $samples[] = $metrics;
                        fwrite(STDOUT, PHP_EOL . 'SAMPLE ' . $size . ' ' . $name . ' ' . $run . ' ' . json_encode($metrics) . PHP_EOL);
                    }
                    unset($response, $logs, $metrics, $log);
                }
                $median = [];
                foreach (array_keys($samples[0]) as $key) {
                    $values = array_column($samples, $key);
                    sort($values, SORT_NUMERIC);
                    $median[$key] = $values[1];
                }
                fwrite(STDOUT, PHP_EOL . 'MEDIAN ' . $size . ' ' . $name . ' ' . json_encode($median) . PHP_EOL);
            }
            $this->assertSame(1, $db->transactionLevel());
        } finally {
            $db->rollBack();
            $this->travelBack();
        }
        $this->assertSame(0, $db->transactionLevel());
        $this->assertFalse($db->getPdo()->inTransaction());
        $this->assertSame($before, $this->benchmarkCounts());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
        fwrite(STDOUT, PHP_EOL . 'SCALE ' . $size . ' ROLLBACK VERIFIED' . PHP_EOL);
    }

    public function test_scale_small(): void
    {
        $this->runScaleBenchmark(1000);
    }

    private function profileExecutionPlans(int $periodId): void
    {
        $db = DB::connection('mysql');
        foreach (['registrations', 'whatsapp_logs'] as $table) {
            foreach ($db->select('SHOW INDEX FROM ' . $table) as $index) {
                fwrite(STDOUT, PHP_EOL . 'INDEX ' . $table . ' ' . json_encode($index) . PHP_EOL);
            }
        }
        $sources = [
            'EP01' => ' FROM whatsapp_logs w WHERE EXISTS (SELECT 1 FROM registrations r WHERE r.id = w.registration_id AND r.period_id = ?)',
            'EP02' => ' FROM whatsapp_logs w INNER JOIN registrations r ON r.id = w.registration_id WHERE r.period_id = ?',
            'EP03' => ' FROM whatsapp_logs w WHERE w.registration_id IN (SELECT r.id FROM registrations r WHERE r.period_id = ?)',
        ];
        $columns = 'w.id, w.provider, w.status, w.provider_message_id, w.attempt_count, w.outbound_state, w.outbound_started_at, w.outbound_retryable, w.delivery_status';
        $reference = [];
        foreach ($sources as $name => $source) {
            $queries = [
                'A' => 'SELECT ' . $columns . $source . ' ORDER BY w.id ASC LIMIT 500',
                'B' => 'SELECT w.*' . $source . ' ORDER BY w.id DESC LIMIT 15',
                'C' => 'SELECT COUNT(*) AS aggregate' . $source,
            ];
            foreach ($queries as $suffix => $sql) {
                $key = $name . $suffix;
                $rows = $db->select($sql, [$periodId]);
                if ($name === 'EP01') {
                    $reference[$suffix] = json_encode($rows);
                } else {
                    $this->assertSame($reference[$suffix], json_encode($rows), $key);
                }
                $this->assertSame(match ($suffix) { 'A' => 500, 'B' => 15, default => 1 }, count($rows));
                if ($suffix === 'C') { $this->assertSame(10000, (int) $rows[0]->aggregate); }
                foreach (['EXPLAIN', 'ANALYZE'] as $mode) {
                    $result = $db->select($mode . ' FORMAT=JSON ' . $sql, [$periodId]);
                    $plan = array_values((array) $result[0])[0];
                    fwrite(STDOUT, PHP_EOL . $key . ' ' . $mode . ' ' . preg_replace('/\s+/', ' ', $plan) . PHP_EOL);
                }
            }
        }
        fwrite(STDOUT, PHP_EOL . 'EXECUTION PLAN EQUIVALENCE VERIFIED' . PHP_EOL);
    }

    public function test_scale_medium(): void
    {
        $this->runScaleBenchmark(10000);
    }

    public function test_scale_large(): void
    {
        $this->runScaleBenchmark(50000);
    }

    public function test_scale_additional(): void
    {
        $this->assertSafeBenchmarkDatabase();
        Http::preventStrayRequests();
        Queue::fake();
        $this->freezeTime();
        $before = $this->benchmarkCounts();
        $db = DB::connection('mysql');
        $db->beginTransaction();
        try {
            $fixture = $this->createBenchmarkFixture(2090);
            $ids = $this->cr9yMnTm4NSzvG9rrwjM2ec8xZgh1cafXH8($fixture, 2000);
            $expected = $this->createBenchmarkLogs($ids);
            $other = $this->createBenchmarkFixture(2091);
            $otherIds = $this->cr9yMnTm4NSzvG9rrwjM2ec8xZgh1cafXH8($other, 20, 2000);
            $this->createBenchmarkLogs($otherIds);
            $now = now();
            DB::table('whatsapp_logs')->insert(array_fill(0, 20, [
                'registration_id' => null,
                'provider' => 'FAKE',
                'phone' => '000000000000',
                'message_type' => 'registration_success',
                'message' => 'Synthetic orphan benchmark log.',
                'status' => 'SUCCESS',
                'attempt_count' => 1,
                'provider_message_id' => 'fake-message-id',
                'created_at' => $now,
                'updated_at' => $now,
            ]));
            $this->assertSame(10000, array_sum($expected));
            $this->assertSame($before['whatsapp_logs'] + 10120, DB::table('whatsapp_logs')->count());
            [$user, $period] = $fixture;
            $registration = DB::table('registrations')->where('id', $ids[0])->first();
            $sample = DB::table('whatsapp_logs')->where('registration_id', $ids[0])->where('outbound_state', 'CONFIRMED')->orderBy('id')->first();
            $this->assertNotNull($sample);
            $this->actingAs($user);
            $scenarios = [
                'BM04' => [['status' => 'SUCCESS'], 8800, 1],
                'BM05' => [['message_type' => 'registration_success'], 2000, 1],
                'BM06' => [['q' => $sample->phone], 5, 1],
                'BM07' => [['q' => $registration->full_name], 5, 1],
                'BM08' => [['q' => $sample->provider_message_id], 1, 1],
                'BM09' => [['status' => 'SUCCESS', 'display_status' => 'READ'], 3500, 1],
                'BM10' => [['display_status' => 'READ', 'page' => 234], 3500, 234],
            ];
            $resolver = app(\App\Services\WhatsappDisplayStatusService::class);
            foreach ($scenarios as $name => [$filters, $total, $page]) {
                $samples = [];
                for ($run = 0; $run <= 3; $run++) {
                    [$response, $metrics] = $this->measureBenchmarkRequest(array_merge(['period_id' => $period->id], $filters));
                    $this->assertSame($expected, $response->viewData('displaySummary'), $name);
                    $logs = $response->viewData('logs');
                    $this->assertSame($total, $logs->total(), $name);
                    $this->assertSame($page, $logs->currentPage(), $name);
                    $this->assertSame((int) ceil($total / 15), $logs->lastPage(), $name);
                    $this->assertSame(min(15, $total - (($page - 1) * 15)), $logs->count(), $name);
                    foreach ($logs as $log) {
                        $this->assertSame($period->id, $log->registration->period_id);
                        $this->assertSame($resolver->resolve($log, now()), $response->viewData('displayStatusById')[$log->id]);
                        if (isset($filters['status'])) { $this->assertSame($filters['status'], $log->status); }
                        if (isset($filters['message_type'])) { $this->assertSame($filters['message_type'], $log->message_type); }
                        if (isset($filters['display_status'])) { $this->assertSame($filters['display_status'], $response->viewData('displayStatusById')[$log->id]); }
                        if (in_array($name, ['BM06', 'BM07'], true)) { $this->assertSame($registration->id, $log->registration_id); }
                        if ($name === 'BM08') { $this->assertSame($sample->id, $log->id); }
                    }
                    if ($run > 0) {
                        $samples[] = $metrics;
                        fwrite(STDOUT, PHP_EOL . 'SAMPLE 10000 ' . $name . ' ' . $run . ' ' . json_encode($metrics) . PHP_EOL);
                    }
                    unset($response, $logs, $metrics, $log);
                }
                $median = [];
                foreach (array_keys($samples[0]) as $key) {
                    $values = array_column($samples, $key);
                    sort($values, SORT_NUMERIC);
                    $median[$key] = $values[1];
                }
                fwrite(STDOUT, PHP_EOL . 'MEDIAN 10000 ' . $name . ' ' . json_encode($median) . PHP_EOL);
            }
            $this->assertSame(1, $db->transactionLevel());
        } finally {
            $db->rollBack();
            $this->travelBack();
        }
        $this->assertSame(0, $db->transactionLevel());
        $this->assertFalse($db->getPdo()->inTransaction());
        $this->assertSame($before, $this->benchmarkCounts());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
        fwrite(STDOUT, PHP_EOL . 'ADDITIONAL SCENARIOS ROLLBACK VERIFIED' . PHP_EOL);
    }
}
