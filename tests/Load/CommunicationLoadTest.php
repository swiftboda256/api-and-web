<?php

use App\Jobs\DispatchCommunicationJob;
use App\Jobs\SendCommunicationDeliveryJob;
use App\Models\Communication;
use App\Models\CommunicationDelivery;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Communication\CommunicationService;
use App\Services\Sms\Contracts\SmsGateway;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Kreait\Firebase\Contract\Messaging;
use Spatie\Permission\Models\Role;
use Tests\Fakes\FakeFcmMessaging;
use Tests\Fakes\FakeSmsGateway;

/*
 * Load test for Communications: one broadcast to many recipients on push + email + SMS,
 * processed by a real queue worker (queue:work on the database queue, in this process),
 * the way production runs it. Prints a timing report and writes it to
 * storage/logs/communication-load-test.log.
 *
 *   LOAD_TEST=1 php artisan test --testsuite=Load
 *
 * Runs with DatabaseTruncation (tests/Pest.php), not RefreshDatabase: rows are committed
 * like in production, and the test database's tables are emptied before each test.
 *
 * Knobs (env):
 *   LOAD_TEST_RECIPIENTS=200        customers to send to
 *   LOAD_TEST_SMS_LATENCY_MS=100    how long each fake EgoSMS call takes
 *   LOAD_TEST_SMS_FAIL_EVERY=25     every Nth SMS fails as EgoSMS would (0 = none)
 *   LOAD_TEST_FCM_LATENCY_MS=50     how long each fake FCM call takes
 *   LOAD_TEST_FANOUT_ROWS=20000     size of the fan-out test
 *   LOAD_TEST_MAILER=smtp           mailer emails go through (the real one in .env)
 *   LOAD_TEST_MAILPIT_URL=http://127.0.0.1:8025   to check the emails arrived (optional)
 *   LOAD_TEST_ALLOW_REMOTE_MAIL=1   allow a mail server that isn't local: recipients are
 *                                   @example.test addresses, so only do this on purpose
 *
 * SMS and FCM are faked (no cost, no real phones); email goes through the configured
 * mailer for real, so only a local catcher such as Mailpit is allowed by default.
 */

function loadTestEnabled(): bool
{
    return (bool) env('LOAD_TEST', false);
}

/**
 * Inserts $count active customers in bulk (factories would take minutes at this size):
 * every 5th has no email; 70% have an active device with an FCM token, of which every
 * 20th token is dead (app uninstalled). Returns the dead tokens.
 *
 * @return list<string>
 */
function seedLoadTestCustomers(int $count, string $runId): array
{
    $roleId = Role::findOrCreate('customer', 'web')->id;
    $password = Hash::make('password');
    $now = now();
    $deadTokens = [];

    foreach (array_chunk(range(1, $count), 1000) as $chunk) {
        $users = array_map(fn (int $i): array => [
            'first_name' => 'Load',
            'last_name' => "Customer {$i}",
            'email' => $i % 5 === 0 ? null : "load-{$runId}-{$i}@example.test",
            'phone' => '25670'.str_pad((string) $i, 7, '0', STR_PAD_LEFT),
            'password' => $password,
            'status' => 'active',
            'referral_code' => strtoupper($runId).str_pad((string) $i, 7, '0', STR_PAD_LEFT),
            'created_at' => $now,
            'updated_at' => $now,
        ], $chunk);

        DB::table('users')->insert($users);

        $ids = DB::table('users')->whereIn('phone', array_column($users, 'phone'))->pluck('id', 'phone');

        DB::table('model_has_roles')->insert($ids->values()->map(fn (int $id): array => [
            'role_id' => $roleId,
            'model_type' => (new User)->getMorphClass(),
            'model_id' => $id,
        ])->all());

        $devices = [];

        foreach ($chunk as $i) {
            if ($i % 10 >= 7) {
                continue; // 30% never signed in on a device
            }

            $token = "load-{$runId}-token-{$i}";

            if ($i % 20 === 1) {
                $deadTokens[] = $token;
            }

            $devices[] = [
                'user_id' => $ids['25670'.str_pad((string) $i, 7, '0', STR_PAD_LEFT)],
                'device_type' => $i % 2 === 0 ? 'android' : 'ios',
                'device_id' => "load-{$runId}-device-{$i}",
                'fcm_token' => $token,
                'active' => true,
                'last_seen_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('user_devices')->insert($devices);
    }

    return $deadTokens;
}

/**
 * Writes the report to the console and storage/logs/communication-load-test.log.
 *
 * @param  list<string>  $lines
 */
function loadTestReport(string $title, array $lines): void
{
    $text = "\n=== {$title} (".now()->toDateTimeString().") ===\n".implode("\n", $lines)."\n";

    fwrite(STDERR, $text);
    file_put_contents(storage_path('logs/communication-load-test.log'), $text, FILE_APPEND);
}

function ms(float $seconds): string
{
    return number_format($seconds * 1000, 0).' ms';
}

it('sends one broadcast on push, email and SMS to many recipients through a real queue worker', function () {
    $recipients = (int) env('LOAD_TEST_RECIPIENTS', 200);
    $smsLatency = (int) env('LOAD_TEST_SMS_LATENCY_MS', 100);
    $smsFailEvery = (int) env('LOAD_TEST_SMS_FAIL_EVERY', 25);
    $fcmLatency = (int) env('LOAD_TEST_FCM_LATENCY_MS', 50);
    $mailer = (string) env('LOAD_TEST_MAILER', 'smtp');
    $mailpit = rtrim((string) env('LOAD_TEST_MAILPIT_URL', 'http://127.0.0.1:8025'), '/');
    $runId = Str::lower(Str::random(6));

    // Email goes out for real: refuse anything but a local catcher unless told otherwise.
    $mailHost = (string) config("mail.mailers.{$mailer}.host", '');
    $isLocalMail = in_array($mailHost, ['127.0.0.1', 'localhost', '0.0.0.0', '::1', 'mailpit', 'mailhog'], true);
    expect($isLocalMail || env('LOAD_TEST_ALLOW_REMOTE_MAIL'))
        ->toBeTrue("Mailer [{$mailer}] points at [{$mailHost}], not a local catcher. Set LOAD_TEST_ALLOW_REMOTE_MAIL=1 to send there anyway.");

    config([
        'queue.default' => 'database', // as in production (the test env otherwise runs jobs inline)
        'mail.default' => $mailer,
    ]);

    $sms = new FakeSmsGateway($smsLatency, $smsFailEvery);
    $this->app->instance(SmsGateway::class, $sms);

    $seedStart = microtime(true);
    $deadTokens = seedLoadTestCustomers($recipients, $runId);
    $seedTime = microtime(true) - $seedStart;

    $fcm = new FakeFcmMessaging($fcmLatency, $deadTokens);
    $this->app->instance(Messaging::class, $fcm->messaging());

    $admin = User::factory()->create();
    $service = app(CommunicationService::class);
    $channels = ['push', 'email', 'sms'];
    $title = "Load test [{$runId}]";
    $body = 'Rides are 10% off this weekend. Open the Swift Boda app to book.';

    // --- What the admin waits for: the compose preview, then pressing Send --------------
    $start = microtime(true);
    $preview = $service->preview(['customer'], [], $channels, $body);
    $previewTime = microtime(true) - $start;

    $start = microtime(true);
    $communication = $service->send([
        'title' => $title,
        'body' => $body,
        'channels' => $channels,
        'target_roles' => ['customer'],
        'sms_cost_acknowledged_amount' => $preview['sms_cost'],
    ], $admin);
    $sendTime = microtime(true) - $start;

    expect(DB::table('jobs')->count())->toBe(1); // just the fan-out job so far

    // --- The worker: time every job, and count its queries --------------------------------
    $channelOf = CommunicationDelivery::query()->where('communication_id', $communication->id)->pluck('channel', 'id');
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    /** @var array<string, list<array{0: float, 1: int}>> $jobStats label => [[seconds, queries], ...] */
    $jobStats = [];
    $jobStart = [];
    Event::listen(JobProcessing::class, function (JobProcessing $event) use (&$jobStart, &$queries): void {
        $jobStart[$event->job->getJobId()] = [microtime(true), $queries];
    });
    Event::listen(JobProcessed::class, function (JobProcessed $event) use (&$jobStart, &$jobStats, &$queries, $channelOf): void {
        [$startedAt, $queriesBefore] = $jobStart[$event->job->getJobId()];
        $command = unserialize($event->job->payload()['data']['command']);
        $label = $command instanceof SendCommunicationDeliveryJob
            ? 'deliver: '.$channelOf[$command->deliveryId]
            : class_basename($command);
        $jobStats[$label][] = [microtime(true) - $startedAt, $queries - $queriesBefore];
    });

    $emailsSent = 0;
    Event::listen(MessageSent::class, function () use (&$emailsSent): void {
        $emailsSent++;
    });

    $start = microtime(true);
    Artisan::call('queue:work', [
        'connection' => 'database',
        '--queue' => implode(',', array_filter(['default', CommunicationService::queue()])),
        '--stop-when-empty' => true,
        '--sleep' => 0,
        '--tries' => 1,
        '--memory' => 4096, // the test process itself is big; don't let the worker stop early
    ]);
    $workerTime = microtime(true) - $start;

    // --- Read back the log -----------------------------------------------------------------
    $communication->refresh();
    $log = CommunicationDelivery::query()
        ->where('communication_id', $communication->id)
        ->selectRaw('channel, status, failure_reason, count(*) as total')
        ->groupBy('channel', 'status', 'failure_reason')
        ->get();
    $count = fn (string $channel, string $status, ?string $reason = null) => (int) $log
        ->where('channel', $channel)->where('status', $status)
        ->when($reason !== null, fn ($rows) => $rows->where('failure_reason', $reason))
        ->sum('total');

    $withDevice = count(array_filter(range(1, $recipients), fn (int $i): bool => $i % 10 < 7));
    $withEmail = $recipients - intdiv($recipients, 5);

    // Did the emails really arrive? (when a Mailpit API is reachable; cleaned up after)
    // Mailpit keeps about 500 messages by default and prunes older ones, so the count is
    // only compared for runs that send fewer emails than that.
    $mailpitFound = null;
    $mailpitResult = 'not checked (Mailpit API not reachable)';

    try {
        $query = ['query' => "subject:\"{$title}\""];
        $mailpitFound = (int) Http::timeout(5)->get("{$mailpit}/api/v1/search", $query + ['limit' => 1])->throw()->json('messages_count');
        Http::timeout(30)->delete("{$mailpit}/api/v1/search", $query);
        $mailpitResult = "{$mailpitFound} of {$withEmail} found in Mailpit (then deleted)"
            .($withEmail > 400 ? '; not compared, above what Mailpit keeps by default' : '');
    } catch (ConnectionException) {
        // optional check
    }

    // --- Report ---------------------------------------------------------------------------
    $deliveries = $recipients * count($channels);
    $lines = [
        "Recipients: {$recipients} customers × ".count($channels).' channels = '.number_format($deliveries).' log rows',
        "Simulated provider time: SMS {$smsLatency} ms/call, FCM {$fcmLatency} ms/call; email via [{$mailer}] {$mailHost}",
        'Seeding test data: '.ms($seedTime).' (not part of the service)',
        '',
        'Admin waits for:',
        '  compose preview (reach + cost)  '.ms($previewTime),
        '  pressing Send (write log rows)  '.ms($sendTime),
        '',
        'Queue worker (1 worker): '.ms($workerTime).' total, '.number_format($deliveries / max($workerTime, 0.001), 1).' log rows/second',
    ];

    foreach (collect($jobStats)->sortKeys() as $label => $runs) {
        $times = array_column($runs, 0);
        $queryCounts = array_column($runs, 1);
        sort($times);
        $simulated = match ($label) {
            'deliver: sms' => $smsLatency / 1000,
            'deliver: push' => $fcmLatency / 1000,
            default => 0.0,
        };
        $lines[] = sprintf(
            '  %-26s %5d jobs  avg %7s  p95 %7s  max %7s  our overhead avg %7s  queries/job avg %.1f max %d',
            $label,
            count($runs),
            ms(array_sum($times) / count($times)),
            ms($times[(int) floor((count($times) - 1) * 0.95)]),
            ms(end($times)),
            ms(max(array_sum($times) / count($times) - $simulated, 0)),
            array_sum($queryCounts) / count($queryCounts),
            max($queryCounts),
        );
    }

    $lines[] = '';
    $lines[] = "Email check: {$mailpitResult}";
    $lines[] = 'Peak memory: '.number_format(memory_get_peak_usage(true) / 1048576, 0).' MB';

    loadTestReport('Communication load test', $lines);

    // --- Everything went out exactly once, and the log matches (checked after the report,
    // so a failure still leaves the numbers) ------------------------------------------------
    expect($communication->status)->toBe(Communication::STATUS_COMPLETED)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and($log->where('status', 'pending')->sum('total'))->toBe(0)
        // push: one FCM call per device, dead tokens logged as failed and switched off
        ->and($fcm->calls)->toBe($withDevice)
        ->and($fcm->duplicates())->toBe([])
        ->and($count('push', 'sent'))->toBe($withDevice - count($deadTokens))
        ->and($count('push', 'failed', CommunicationService::NO_PUSH_DEVICE))->toBe($recipients - $withDevice)
        ->and($count('push', 'failed'))->toBe($recipients - $withDevice + count($deadTokens))
        ->and(UserDevice::query()->whereIn('fcm_token', $deadTokens)->where('active', true)->count())->toBe(0)
        ->and(DB::table('notifications')->where('type', CommunicationService::PUSH_TYPE)->count())->toBe($withDevice)
        // email: everyone with an address, through the real mailer
        ->and($emailsSent)->toBe($withEmail)
        ->and($count('email', 'sent'))->toBe($withEmail)
        ->and($count('email', 'failed', CommunicationService::NO_EMAIL))->toBe($recipients - $withEmail)
        // sms: every number exactly once (a duplicate would be billed twice)
        ->and($sms->calls)->toBe($recipients)
        ->and($sms->duplicates())->toBe([])
        ->and($count('sms', 'failed', FakeSmsGateway::FAILURE))->toBe($sms->failures)
        ->and($count('sms', 'sent'))->toBe($recipients - $sms->failures);

    if ($mailpitFound !== null && $withEmail <= 400) {
        expect($mailpitFound)->toBe($withEmail);
    }
})->group('load')->skip(! loadTestEnabled(), 'Load test: run with LOAD_TEST=1 (see the top of this file).');

it('fans a very large broadcast out to delivery jobs well within the fan-out job timeout', function () {
    $rows = (int) env('LOAD_TEST_FANOUT_ROWS', 20000);
    config(['queue.default' => 'database']);

    $communication = Communication::query()->create([
        'title' => 'Fan-out load test',
        'body' => 'Hello',
        'channels' => ['sms'],
        'status' => Communication::STATUS_QUEUED,
        'recipients_count' => $rows,
    ]);

    $now = now();
    foreach (array_chunk(range(1, $rows), 2000) as $chunk) {
        CommunicationDelivery::query()->insert(array_map(fn (int $i): array => [
            'communication_id' => $communication->id,
            'channel' => 'sms',
            'destination' => '25670'.str_pad((string) $i, 7, '0', STR_PAD_LEFT),
            'status' => CommunicationDelivery::STATUS_PENDING,
            'created_at' => $now,
            'updated_at' => $now,
        ], $chunk));
    }

    $job = new DispatchCommunicationJob($communication->id);

    $start = microtime(true);
    $job->handle(app(CommunicationService::class));
    $elapsed = microtime(true) - $start;

    $perSecond = $rows / max($elapsed, 0.001);

    loadTestReport('Communication fan-out test', [
        'Pending log rows: '.number_format($rows),
        'DispatchCommunicationJob: '.ms($elapsed).' ('.number_format($perSecond, 0).' delivery jobs queued/second)',
        "Its timeout is {$job->timeout} s: at this rate it can fan out about ".number_format($perSecond * $job->timeout, 0).' rows before the worker kills it',
        'Note: production hardware is slower than a dev machine; treat that limit as an upper bound.',
    ]);

    expect(DB::table('jobs')->count())->toBe($rows)
        ->and($communication->fresh()->status)->toBe(Communication::STATUS_SENDING)
        ->and($elapsed)->toBeLessThan($job->timeout / 2); // leave room for slower production hardware
})->group('load')->skip(! loadTestEnabled(), 'Load test: run with LOAD_TEST=1 (see the top of this file).');
