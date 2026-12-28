<?php

namespace GemaDigital\Tests\Logging;

use Error;
use GemaDigital\Logging\DashboardReporter;
use GemaDigital\Tests\Fixtures\FakeDashboard;
use GemaDigital\Tests\Fixtures\Import;
use GemaDigital\Tests\TestCase;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\Attributes\WithEnv;
use Orchestra\Testbench\Attributes\WithMigration;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\ErrorHandler\Error\FatalError;

class DashboardReporterTest extends TestCase
{
    public function test_sends_what_a_request_logged_once_its_response_is_out(): void
    {
        $this->app->setBasePath('/home/forge/shop.example.com/releases/20261225');
        Route::post('orders/{order}', function (): int {
            Log::error('The order has no lines', ['order' => 123]);

            return count($this->dashboard()->requests);
        });

        $this->post('http://shop.example.com/orders/123?token=abc', ['name' => 'Ana'], ['Cookie' => 'session=abc'])->assertContent('0');

        [$request] = $this->dashboard()->requests;
        $this->assertSame(['POST', self::URL], [$request->getMethod(), (string) $request->getUri()]);
        $this->assertSame(
            ['Bearer '.self::KEY, 'application/json', 'application/json'],
            array_map($request->getHeaderLine(...), ['Authorization', 'Accept', 'Content-Type']),
        );
        $this->assertEquals(
            ['connect_timeout' => 1, 'timeout' => 2, 'allow_redirects' => false, 'http_errors' => false],
            array_intersect_key($this->dashboard()->options, array_flip(['connect_timeout', 'timeout', 'allow_redirects', 'http_errors'])),
        );

        $report = $this->dashboard()->reports(0);
        $error = $report['errors'][0];
        unset($report['errors'], $error['file'], $error['line'], $error['function'], $error['trace']);
        $this->assertSame([
            'v' => 1,
            'app' => config('app.name'),
            'url' => config('app.url'),
            'env' => 'production',
            'site' => 'shop.example.com',
            'server' => gethostname(),
            'php' => PHP_VERSION,
            'laravel' => $this->app->version(),
        ], $report);
        $this->assertSame([
            'level' => 'error',
            'count' => 1,
            'class' => null,
            'message' => 'The order has no lines',
            'context' => ['order' => 123],
            'host' => 'shop.example.com',
            'method' => 'POST',
            'route' => 'orders/{order}',
            'job' => null,
            'command' => null,
        ], $error);
    }

    public function test_sends_the_exception_a_request_ended_with(): void
    {
        Route::get('broken', fn () => throw new RuntimeException('It broke'));

        $this->get('broken')->assertInternalServerError();

        $error = $this->dashboard()->errors()[0];
        $this->assertSame(['error', RuntimeException::class, 'It broke', 'broken'], [$error['level'], $error['class'], $error['message'], $error['route']]);
    }

    public function test_only_sends_errors_and_worse(): void
    {
        foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'] as $level) {
            Log::log($level, "A log of level $level");
        }
        $this->app->terminate();

        $this->assertSame(['error', 'critical', 'alert', 'emergency'], array_column($this->dashboard()->errors(), 'level'));
        $this->assertCount(1, $this->dashboard()->requests);
    }

    #[DataProvider('brokenFiles')]
    public function test_sends_nothing_without_a_url_and_a_key(?string $content): void
    {
        $content === null ? unlink($this->folder.'/logs.json') : $this->putServerFile($content);

        Log::error('An error');
        $this->app->terminate();

        $this->assertSame([], $this->dashboard()->requests);
    }

    /**
     * @return array<string, array{?string}>
     */
    public static function brokenFiles(): array
    {
        return [
            'no file' => [null],
            'an empty file' => [''],
            'not JSON' => ['url=https://dashboard.example.com'],
            'not an object' => ['"https://dashboard.example.com"'],
            'only a URL' => ['{"url": "https://dashboard.example.com"}'],
            'only a key' => ['{"key": "abc"}'],
            'an empty key' => ['{"url": "https://dashboard.example.com", "key": " "}'],
            'neither is text' => ['{"url": ["https://dashboard.example.com"], "key": 1}'],
        ];
    }

    #[WithEnv('LOG_DASHBOARD', 'false')]
    public function test_sends_nothing_when_it_is_off(): void
    {
        $this->assertNothingIsSent();
    }

    #[WithEnv('APP_ENV', 'local')]
    public function test_sends_nothing_from_a_local_environment(): void
    {
        $this->assertNothingIsSent();
    }

    #[WithEnv('APP_ENV', 'testing')]
    public function test_sends_nothing_from_tests(): void
    {
        $this->assertNothingIsSent();
    }

    private function assertNothingIsSent(): void
    {
        $this->app->singleton(DashboardReporter::class, FakeDashboard::class);

        Log::error('An error');
        $this->app->terminate();

        $this->assertSame([], $this->dashboard()->requests);
    }

    #[WithEnv('LOG_DASHBOARD_URL', 'https://other.example.com/api/errors')]
    #[WithEnv('LOG_DASHBOARD_KEY', 'another-key')]
    public function test_the_env_comes_before_the_servers_file(): void
    {
        Log::error('An error');
        $this->app->terminate();

        [$request] = $this->dashboard()->requests;
        $this->assertSame(['https://other.example.com/api/errors', 'Bearer another-key'], [(string) $request->getUri(), $request->getHeaderLine('Authorization')]);
    }

    public function test_the_servers_key_stays_out_of_the_config(): void
    {
        Log::error('An error');
        $this->app->terminate();

        $this->assertCount(1, $this->dashboard()->requests);
        $this->assertStringNotContainsString(self::KEY, (string) json_encode(config()->all()));
    }

    public function test_sends_with_a_cached_config_from_before_it_had_the_settings(): void
    {
        config(['gemadigital.logs' => null]);

        $this->assertTrue(DashboardReporter::enabled());
    }

    public function test_an_error_that_repeats_goes_fewer_and_fewer_times_with_how_many_there_were(): void
    {
        foreach (range(1, 10) as $order) {
            $this->logInARequest("Order $order failed");
        }

        // The 1st, 2nd, 4th and 8th
        $this->assertSame([1, 1, 2, 4], array_column($this->dashboard()->errors(), 'count'));

        // And from the 1st again in the next minute, with the two that weren't told yet
        $this->travel(1)->minutes();
        $this->logInARequest('Order 11 failed');
        $this->logInARequest('Order 12 failed');

        $this->assertSame([1, 1, 2, 4, 3, 1], array_column($this->dashboard()->errors(), 'count'));
    }

    public function test_repeated_errors_in_a_request_go_as_one(): void
    {
        foreach (range(1, 5) as $order) {
            Log::error("Order $order failed");
        }
        Log::error('Another error');
        $this->app->terminate();

        $this->assertCount(1, $this->dashboard()->requests);
        $this->assertSame(['Order 1 failed' => 5, 'Another error' => 1], array_column($this->dashboard()->errors(), 'count', 'message'));
    }

    public function test_a_request_never_has_more_errors_than_the_dashboard_takes(): void
    {
        foreach (range('a', 'z') as $letter) {
            Log::error("Error $letter");
        }
        $this->app->terminate();

        $this->assertCount(20, $this->dashboard()->errors());
    }

    public function test_a_site_where_every_error_is_different_leaves_room_for_others(): void
    {
        foreach (range('a', 'z') as $first) {
            foreach (['a', 'b', 'c'] as $second) {
                $this->logInARequest("Error $first$second");
            }
        }

        $this->assertCount(60, $this->dashboard()->requests);

        // The others go when they happen again
        $this->travel(1)->minutes();
        $this->logInARequest('Error zc');
        $error = $this->dashboard()->errors()[60];
        $this->assertSame(['Error zc', 2], [$error['message'], $error['count']]);
    }

    public function test_sends_only_some_when_it_cannot_keep_count(): void
    {
        file_put_contents($this->folder.'/not-a-folder', '');
        $this->app->useStoragePath($this->folder.'/not-a-folder');

        $this->logInARequest('An error');
        $this->logInARequest('An error');
        $this->assertSame([1, 1], array_column($this->dashboard()->errors(), 'count'));

        // Without this, a dashboard that is down would keep every request waiting
        $this->dashboard()->drawn = false;
        $this->logInARequest('An error');
        $this->logInARequest('Another error');
        $this->assertCount(2, $this->dashboard()->requests);
    }

    public function test_draws_about_one_in_twenty(): void
    {
        $drawn = (fn (): bool => $this->drawn())->bindTo(new DashboardReporter, DashboardReporter::class);

        // Each of these limits fails once in more than a million times
        $times = count(array_filter(array_map(fn (): bool => $drawn(), range(1, 10_000))));
        $this->assertGreaterThan(380, $times);
        $this->assertLessThan(620, $times);
    }

    /**
     * @param  int|'down'  $answer
     */
    #[DataProvider('failures')]
    public function test_stops_for_five_minutes_when_the_dashboard_fails(int|string $answer): void
    {
        $this->dashboard()->answer = is_int($answer) ? $answer : fn () => throw new ConnectException('Connection timed out', new Request('POST', self::URL));

        $this->logInARequest('An error');
        $this->logInARequest('An error');
        $this->logInARequest('Another error');
        $this->assertCount(1, $this->dashboard()->requests);

        $this->travel(299)->seconds();
        $this->dashboard()->answer = 204;
        $this->logInARequest('An error');
        $this->assertCount(1, $this->dashboard()->requests);

        // With the ones it missed
        $this->travel(1)->seconds();
        $this->logInARequest('An error');
        $this->assertCount(2, $this->dashboard()->requests);
        $this->assertSame(4, $this->dashboard()->errors()[1]['count']);
    }

    /**
     * @return array<string, array{int|'down'}>
     */
    public static function failures(): array
    {
        return [
            'no answer' => ['down'],
            'a wrong key' => [401],
            'too many' => [429],
            'its own error' => [500],
            'another address' => [301],
        ];
    }

    public function test_a_dashboard_that_hangs_keeps_one_request_waiting_and_not_each_that_fails(): void
    {
        $another = new FakeDashboard;
        $sent = [];
        $this->dashboard()->answer = function () use ($another, &$sent): int {
            // Meanwhile, in other requests
            $this->logIn($another, 'Order 2 failed');
            $sent[] = count($another->requests);

            // By now the first one ended without telling
            $this->travel(3)->seconds();
            $this->logIn($another, 'Order 3 failed');
            $this->logIn($another, 'Order 4 failed');
            $sent[] = count($another->requests);

            return 204;
        };

        $this->logInARequest('Order 1 failed');

        $this->assertSame([0, 1], $sent);
        $this->assertSame([3], array_column($another->errors(), 'count'));
    }

    public function test_only_one_request_finds_out_whether_the_dashboard_is_back(): void
    {
        $this->dashboard()->answer = 500;
        $this->logInARequest('An error');
        $this->travel(5)->minutes();

        $another = new FakeDashboard;
        $this->dashboard()->answer = function () use ($another): int {
            $this->logIn($another, 'Another error');
            $this->assertSame([], $another->requests);

            return 204;
        };
        $this->logInARequest('An error');
        $this->assertCount(2, $this->dashboard()->requests);

        // It is, so the others go again
        $this->logIn($another, 'Another error');
        $this->assertSame([2], array_column($another->errors(), 'count'));
    }

    public function test_an_error_while_sending_is_not_sent_again(): void
    {
        $this->dashboard()->answer = function (): int {
            Log::error('An error while sending');

            return 204;
        };

        $this->logInARequest('An error');
        $this->app->terminate();

        $this->assertSame(['An error'], array_column($this->dashboard()->errors(), 'message'));
    }

    public function test_the_app_never_sees_an_error_of_the_reporter(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message;
        });

        $this->app->singleton(DashboardReporter::class, fn () => throw new Error('No reporter'));
        Log::error('An error');
        $this->app->terminate();
        event(new Looping('sync', 'default'));

        // A class that can't be read while its error is
        $this->app->singleton(DashboardReporter::class, FakeDashboard::class);
        Log::error('An error', ['exception' => new class extends RuntimeException {}, 'value' => new class
        {
            public function __get(string $name): never
            {
                throw new Error($name);
            }
        }]);
        $this->app->terminate();

        $this->assertSame(['An error', 'An error'], $logged);
    }

    #[WithEnv('APP_RUNNING_IN_CONSOLE', 'true')]
    public function test_a_command_sends_its_first_error_at_once_and_the_others_once_a_minute(): void
    {
        $sent = fn (): array => array_column($this->dashboard()->errors(), 'count', 'message');

        Log::error('The first');
        $this->assertSame(['The first' => 1], $sent());

        $this->travel(30)->seconds();
        Log::error('The second');
        $this->assertSame(['The first' => 1], $sent());

        $this->travel(30)->seconds();
        Log::error('The third');
        $this->assertSame(['The first' => 1, 'The second' => 1, 'The third' => 1], $sent());
        $this->assertCount(2, $this->dashboard()->requests);

        // Or when it ends
        Log::error('The last');
        $this->app->terminate();
        $this->assertCount(3, $this->dashboard()->requests);
    }

    #[WithEnv('APP_RUNNING_IN_CONSOLE', 'true')]
    #[WithMigration('queue')]
    public function test_a_queue_worker_goes_on_and_sends_the_job_of_each_error(): void
    {
        config(['queue.default' => 'database', 'queue.failed.driver' => 'null']);
        Artisan::call('migrate', ['--force' => true]);

        dispatch(new Import('First', fails: true));
        dispatch(new Import('Second', inside: [new Import('Inside the second')]));
        Artisan::call('queue:work', ['--stop-when-empty' => true]);
        Log::error('Logged after them');
        $this->app->terminate();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame([
            'Logged by First' => 'First',
            'Thrown by First' => 'First',
            'Logged by Inside the second' => 'Inside the second',
            'Logged by Second' => 'Second',
            'Logged after them' => null,
        ], array_column($this->dashboard()->errors(), 'job', 'message'));
    }

    public function test_a_job_that_failed_in_a_request_is_over_with_it(): void
    {
        Route::get('import', fn () => dispatch_sync(new Import('Import', fails: true)));
        Route::get('orders', fn () => Log::error('Later'));

        // In the same app, as in Octane
        $this->get('import')->assertInternalServerError();
        $this->get('orders')->assertOk();

        $this->assertSame(
            ['Logged by Import' => 'Import', 'Thrown by Import' => 'Import', 'Later' => null],
            array_column($this->dashboard()->errors(), 'job', 'message'),
        );
    }

    #[WithEnv('APP_RUNNING_IN_CONSOLE', 'true')]
    public function test_an_idle_queue_worker_sends_what_is_waiting(): void
    {
        Log::error('The first');
        Log::error('The second');
        // Anything but null would keep the worker from its other listeners, and false from its jobs
        $this->assertNull(Event::until(new Looping('database', 'default')));
        $this->assertCount(1, $this->dashboard()->requests);

        $this->travel(1)->minutes();
        event(new Looping('database', 'default'));

        $this->assertSame(['The first', 'The second'], array_column($this->dashboard()->errors(), 'message'));
    }

    public function test_running_out_of_memory_leaves_enough_of_it_to_tell(): void
    {
        $message = 'Allowed memory size of 134217728 bytes exhausted (tried to allocate 20480 bytes)';
        $limit = (string) ini_get('memory_limit');
        $low = memory_get_usage(true) + 4 * 1024 * 1024;
        ini_set('memory_limit', (string) $low);

        try {
            // From another process, for one
            Log::error($message);
            $this->assertSame($low, (int) ini_get('memory_limit'));

            Log::error($message, ['exception' => new FatalError($message, 0, ['type' => E_ERROR, 'message' => $message, 'file' => __FILE__, 'line' => __LINE__])]);
            $this->assertGreaterThan(memory_get_usage(true) + 16 * 1024 * 1024, (int) ini_get('memory_limit'));
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    /**
     * Logs an error as if in a request of its own.
     */
    private function logInARequest(string $message): void
    {
        Log::error($message);
        $this->app->terminate();
    }

    /**
     * Logs an error in a request that another of PHP's workers has.
     */
    private function logIn(FakeDashboard $worker, string $message): void
    {
        $worker->record(new MessageLogged('error', $message));
        $worker->requestEnded();
    }
}
