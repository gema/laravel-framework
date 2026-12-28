<?php

namespace GemaDigital;

use Closure;
use GemaDigital\Auth\MagicLink;
use GemaDigital\Console\Commands\DuplicateCommand;
use GemaDigital\Console\Commands\ErrorsTestCommand;
use GemaDigital\Console\Commands\ExportJsonsCommand;
use GemaDigital\Console\Commands\MagicLinkCommand;
use GemaDigital\Console\Commands\MailTestCommand;
use GemaDigital\Console\Commands\PackageCommand;
use GemaDigital\Console\Commands\PublishCommand;
use GemaDigital\Helpers\QueryLogger;
use GemaDigital\Logging\DashboardReporter;
use GemaDigital\Logging\QuickCurl;
use GemaDigital\Mail\MicrosoftGraphTransport;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\MailManager;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Throwable;

class GemaDigitalServiceProvider extends ServiceProvider
{
    /**
     * The console commands to be registered.
     *
     * @var array<class-string>
     */
    protected array $commands = [
        DuplicateCommand::class,
        PackageCommand::class,
        PublishCommand::class,
        ExportJsonsCommand::class,
        MagicLinkCommand::class,
        MailTestCommand::class,
        ErrorsTestCommand::class,
    ];

    /**
     * Perform post-registration booting of services.
     */
    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'gemadigital');
        // Laravel's own strings, such as the emails' greeting and footer; the app's translations come first
        $this->loadJsonTranslationsFrom(__DIR__.'/../resources/lang');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'gemadigital');
        $this->loadRoutesFrom(__DIR__.'/../routes/routes.php');

        // The commands, outside the console too: the admin actions run mail:test with Artisan::call
        $this->commands($this->commands);

        // The maintenance bypass cookie of the admin actions: Laravel checks it before the cookies are decrypted
        EncryptCookies::except('laravel_maintenance');

        // Publishing is only necessary when using the CLI.
        if ($this->app->runningInConsole()) {
            $this->bootForConsole();
        }

        // Log the queries for the debug data of response()->api(). Not in the console (commands, queue workers,
        // tests), where nothing reads them and a long command would keep them all in memory
        if (config('app.debug') && ! $this->app->runningInConsole()) {
            DB::listen(fn (QueryExecuted $log) => QueryLogger::log($log));
        }

        // Mail through Microsoft Graph: MAIL_MAILER=microsoft-graph
        $this->callAfterResolving('mail.manager', function (MailManager $manager): void {
            $manager->extend('microsoft-graph', fn (array $config) => MicrosoftGraphTransport::fromConfig($config));
        });

        $this->registerSocialiteDrivers();

        $this->bootDiscordLogger();

        $this->bootMagicLinkLogin();

        // Blade directives

        // Is (Role, Permission)
        Blade::directive('is', fn ($roles, $permissions = null) => "<?php if (is($roles, $permissions)) { ?>");

        Blade::directive('elseis', fn () => '<?php } else { ?>');

        Blade::directive('endis', fn () => '<?php } ?>');
    }

    /**
     * Register any package services.
     */
    public function register(): void
    {
        // register all configs
        $this->loadConfigs();

        // register the helper functions
        $this->loadHelpers();

        // Login by email code (MAGIC_LINK_LOGIN): the framework's routes take the place of Backpack's (routes.php)
        if (config('gemadigital.magic_link_login')) {
            config(['backpack.base.setup_auth_routes' => false]);
        }

        // From here on, for the errors while the app starts to go too
        $this->registerDashboardReporter();
    }

    /**
     * Console-specific booting.
     *
     * @return void
     */
    protected function bootForConsole()
    {
        // Publishing the configuration file.
        $this->publishes([
            __DIR__.'/../config/gemadigital.php' => config_path('gemadigital.php'),
        ]);

        // Publishing the views.
        $this->publishes([
            __DIR__.'/../resources/views/vendor/backpack/crud' => base_path('resources/views/vendor/backpack/crud'),
        ], 'framework.views');

        // Publishing the translation files.
        $this->publishes([
            __DIR__.'/../resources/lang' => resource_path('lang/vendor/gemadigital'),
        ], 'framework.views');
    }

    /**
     * Load helper methods, for convenience.
     */
    public function loadHelpers(): void
    {
        require_once __DIR__.'/Helpers/GlobalHelpers.php';
        require_once __DIR__.'/Helpers/GeneralHelpers.php';
    }

    /**
     * Socialite drivers from installed socialiteproviders packages, so apps don't need their own listener.
     * Registering again (e.g. in the app's EventServiceProvider) is harmless.
     */
    protected function registerSocialiteDrivers(): void
    {
        // Microsoft login (azure): socialiteproviders/microsoft-azure
        if (class_exists('SocialiteProviders\Azure\AzureExtendSocialite')) {
            Event::listen('SocialiteProviders\Manager\SocialiteWasCalled', 'SocialiteProviders\Azure\AzureExtendSocialite@handle');
        }
    }

    /**
     * Errors to the dashboard: from the event of each log message rather than with a channel, which every app would
     * have to add to its own log stack.
     */
    protected function registerDashboardReporter(): void
    {
        if (! DashboardReporter::enabled()) {
            return;
        }

        $this->app->singleton(DashboardReporter::class);

        // What fails in the reporter stays in it: neither the app nor its log know
        $quietly = fn (Closure $do): Closure => function (mixed $event = null) use ($do): void {
            try {
                $do($this->app->make(DashboardReporter::class), $event);
            } catch (Throwable) {
            }
        };

        Event::listen(MessageLogged::class, $quietly(fn (DashboardReporter $reporter, MessageLogged $event) => $reporter->record($event)));
        Event::listen(JobProcessing::class, $quietly(fn (DashboardReporter $reporter, JobProcessing $event) => $reporter->jobStarted($event->job)));
        Event::listen(JobProcessed::class, $quietly(fn (DashboardReporter $reporter) => $reporter->jobFinished()));
        Event::listen(Looping::class, $quietly(fn (DashboardReporter $reporter) => $reporter->betweenJobs()));

        // After the response and, for what is logged later than that, when PHP ends: Laravel logs the fatal errors then
        $this->app->terminating($quietly(fn (DashboardReporter $reporter) => $reporter->requestEnded()));
        register_shutdown_function($quietly(fn (DashboardReporter $reporter) => $reporter->flush()));
    }

    /**
     * Discord being down must not break what the app was doing when it logged something: on its own, the logger throws
     * the error at the app and waits for an answer with no limit. (marvinlabs/laravel-discord-logger)
     */
    protected function bootDiscordLogger(): void
    {
        // Bound by the package's register(), which is over by now whichever comes first
        $webhook = 'MarvinLabs\DiscordLogger\Contracts\DiscordWebHook';

        if (! $this->app->bound($webhook)) {
            return;
        }

        foreach (config('logging.channels', []) as $name => $channel) {
            if (($channel['via'] ?? null) === 'MarvinLabs\DiscordLogger\Logger') {
                config(["logging.channels.$name.ignore_exceptions" => true]);
            }
        }

        $this->app->bind($webhook, fn ($app, array $options) => $app->make('MarvinLabs\DiscordLogger\Discord\GuzzleWebHook', [
            'http' => QuickCurl::client(['connect_timeout' => 2, 'timeout' => 5]),
            'url' => $options['url'],
        ]));
    }

    /**
     * Login by email code instead of password: when the routes in use are the framework's, cached or not, the
     * theme's login form and My Account page become the framework's. Checked on the request's route, since
     * Laravel loads the routes at the very end of booting.
     */
    protected function bootMagicLinkLogin(): void
    {
        Event::listen(RouteMatched::class, function (): void {
            static $done = false;

            if ($done || ! MagicLink::active()) {
                return;
            }

            $done = true;

            // Backpack's registration_open only shows links to its register form, which is gone;
            // registering by email follows gemadigital.registration_open
            config(['backpack.base.registration_open' => false]);

            // Ahead of the app's own copies of those views too
            View::prependNamespace(Str::before((string) config('backpack.ui.view_namespace'), '::'), __DIR__.'/../resources/views/magic_link/theme');
        });
    }

    /**
     * Load configs methods, for convenience.
     */
    public function loadConfigs(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/gemadigital.php', 'gemadigital');

        // Extra mailers (microsoft-graph)
        $this->replaceConfigRecursivelyFrom(__DIR__.'/../config/mail.php', 'mail');
    }
}
