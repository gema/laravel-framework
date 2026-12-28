<?php

/**
 * What the framework uses of marvinlabs/laravel-discord-logger, which most apps have and this package doesn't: the same
 * names, and the same failures when Discord is down.
 */

namespace MarvinLabs\DiscordLogger\Contracts {
    interface DiscordWebHook
    {
        public function send(string $message): void;
    }
}

namespace MarvinLabs\DiscordLogger\Discord {
    use GuzzleHttp\Client;
    use MarvinLabs\DiscordLogger\Contracts\DiscordWebHook;

    class GuzzleWebHook implements DiscordWebHook
    {
        public function __construct(protected Client $http, protected string $url) {}

        public function send(string $message): void
        {
            $this->http->post($this->url, ['json' => ['content' => $message]]);
        }
    }
}

namespace MarvinLabs\DiscordLogger {
    use Exception;
    use GuzzleHttp\Client;
    use Illuminate\Support\ServiceProvider as BaseServiceProvider;
    use MarvinLabs\DiscordLogger\Contracts\DiscordWebHook;
    use MarvinLabs\DiscordLogger\Discord\GuzzleWebHook;
    use Monolog\Handler\AbstractProcessingHandler;
    use Monolog\Logger as Monolog;
    use Monolog\LogRecord;

    class ServiceProvider extends BaseServiceProvider
    {
        public function register(): void
        {
            $this->app->bind(DiscordWebHook::class, fn ($app, array $options): GuzzleWebHook => new GuzzleWebHook(new Client, $options['url']));
        }
    }

    class Logger
    {
        /**
         * @param  array<string, mixed>  $config
         */
        public function __invoke(array $config): Monolog
        {
            $discord = app(DiscordWebHook::class, ['url' => $config['url']]);

            return new Monolog('discord', [new class($discord, $config['ignore_exceptions'] ?? false) extends AbstractProcessingHandler
            {
                public function __construct(private DiscordWebHook $discord, private bool $ignoreExceptions)
                {
                    parent::__construct();
                }

                protected function write(LogRecord $record): void
                {
                    try {
                        $this->discord->send($record->message);
                    } catch (Exception $e) {
                        throw_unless($this->ignoreExceptions, $e);
                    }
                }
            }]);
        }
    }
}
