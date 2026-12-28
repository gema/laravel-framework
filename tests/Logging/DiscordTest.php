<?php

namespace GemaDigital\Tests\Logging;

use GemaDigital\GemaDigitalServiceProvider;
use GemaDigital\Tests\TestCase;
use Illuminate\Support\Facades\Log;
use MarvinLabs\DiscordLogger\Contracts\DiscordWebHook;
use MarvinLabs\DiscordLogger\Logger;
use MarvinLabs\DiscordLogger\ServiceProvider;
use PHPUnit\Framework\Attributes\TestWith;

class DiscordTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        require_once __DIR__.'/../Fixtures/discord.php';
    }

    protected function getPackageProviders($app): array
    {
        $providers = [GemaDigitalServiceProvider::class, ServiceProvider::class];

        return $this->dataName() === 'registered before ours' ? array_reverse($providers) : $providers;
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'logging.default' => 'discord_alerts',
            // Nothing listens there
            'logging.channels.discord_alerts' => ['driver' => 'custom', 'via' => Logger::class, 'url' => 'http://127.0.0.1:1'],
        ]);
    }

    #[TestWith([], 'registered after ours')]
    #[TestWith([], 'registered before ours')]
    public function test_discord_down_does_not_break_what_was_logging(): void
    {
        Log::error('An error');
        $this->app->terminate();

        $this->assertSame(['An error'], array_column($this->dashboard()->errors(), 'message'));
    }

    #[TestWith([], 'registered after ours')]
    #[TestWith([], 'registered before ours')]
    public function test_discord_has_a_limit_of_time_to_answer(): void
    {
        $webhook = $this->app->make(DiscordWebHook::class, ['url' => 'https://discord.example.com']);
        $client = (fn (): mixed => $this->http)->call($webhook);
        $options = (fn (): mixed => $this->config)->call($client);

        $this->assertSame([2, 5], [$options['connect_timeout'] ?? null, $options['timeout'] ?? null]);
    }

    public function test_only_its_channels_ignore_their_exceptions(): void
    {
        $this->assertSame(['discord_alerts' => true], array_filter(array_map(
            fn (array $channel): mixed => $channel['ignore_exceptions'] ?? null,
            config('logging.channels'),
        )));
    }
}
