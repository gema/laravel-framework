<?php

namespace GemaDigital\Tests\Console;

use GemaDigital\Tests\TestCase;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Orchestra\Testbench\Attributes\WithEnv;

class ErrorsTestCommandTest extends TestCase
{
    public function test_sends_an_error_and_says_where_to(): void
    {
        $this->assertRuns(0, 'Sending to '.self::URL.", with the key from $this->folder/logs.json...\nSent.");

        $this->assertSame(['Test error, sent with errors:test'], array_column($this->dashboard()->errors(), 'message'));
    }

    #[WithEnv('LOG_DASHBOARD_URL', self::URL)]
    #[WithEnv('LOG_DASHBOARD_KEY', self::KEY)]
    public function test_says_when_the_key_is_the_one_in_the_env(): void
    {
        $this->assertRuns(0, 'Sending to '.self::URL.", with the key from .env...\nSent.");
    }

    public function test_says_what_the_dashboard_answered(): void
    {
        $this->dashboard()->answer = 401;

        $this->assertRuns(1, 'Sending to '.self::URL.", with the key from $this->folder/logs.json...\nNot sent: the dashboard answered 401 Unauthorized.");
    }

    public function test_says_why_there_was_no_answer(): void
    {
        $this->dashboard()->answer = fn () => throw new ConnectException('Connection refused', new Request('POST', self::URL));

        $this->assertRuns(1, 'Sending to '.self::URL.", with the key from $this->folder/logs.json...\nNot sent: Connection refused");
    }

    public function test_says_when_the_server_has_no_file(): void
    {
        unlink($this->folder.'/logs.json');

        $this->assertRuns(1, "Not sent: there is no $this->folder/logs.json, nor LOG_DASHBOARD_URL and LOG_DASHBOARD_KEY in the .env.");
    }

    public function test_says_when_the_file_is_wrong_without_showing_it(): void
    {
        $this->putServerFile('{"key": "'.self::KEY.'"');

        $this->assertRuns(1, "Not sent: $this->folder/logs.json has no URL and key that can be read, nor LOG_DASHBOARD_URL and LOG_DASHBOARD_KEY in the .env.");
    }

    #[WithEnv('LOG_DASHBOARD', 'false')]
    public function test_says_when_it_is_off(): void
    {
        $this->assertRuns(1, 'Not sent: this site sends no errors, with LOG_DASHBOARD=false or as a production environment.');
    }

    public function test_the_others_go_again_once_it_got_there(): void
    {
        $this->dashboard()->answer = 500;
        Log::error('The first');
        $this->app->terminate();

        $this->dashboard()->answer = 204;
        Log::error('The second');
        $this->app->terminate();
        $this->assertCount(1, $this->dashboard()->requests);

        Artisan::call('errors:test');
        Log::error('The third');
        $this->app->terminate();
        $this->assertCount(3, $this->dashboard()->requests);
    }

    /**
     * The whole output, so the key isn't in it.
     */
    private function assertRuns(int $status, string $output): void
    {
        $this->assertSame([$status, $output], [Artisan::call('errors:test'), trim(Artisan::output())]);
    }
}
