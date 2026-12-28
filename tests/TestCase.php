<?php

namespace GemaDigital\Tests;

use GemaDigital\GemaDigitalServiceProvider;
use GemaDigital\Logging\DashboardReporter;
use GemaDigital\Tests\Fixtures\FakeDashboard;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\Attributes\WithEnv;
use Orchestra\Testbench\TestCase as BaseTestCase;

/**
 * A site in production, on a server with the file that turns the errors to the dashboard on.
 */
#[WithEnv('APP_ENV', 'production')]
#[WithEnv('APP_RUNNING_IN_CONSOLE', 'false')]
abstract class TestCase extends BaseTestCase
{
    protected const URL = 'https://dashboard.example.com/api/errors';

    protected const KEY = 'the-key-nobody-sees';

    /**
     * A folder of each test's own, with the site's storage and the server's file.
     */
    protected string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/gemadigital-tests/'.bin2hex(random_bytes(8));
        (new Filesystem)->ensureDirectoryExists($this->folder.'/storage/framework/views');
        $this->putServerFile((string) json_encode(['url' => self::URL, 'key' => self::KEY]));

        parent::setUp();

        // Away from the end of a minute, for the counts of each one
        $this->travelTo('2026-12-25 10:00:00');
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        (new Filesystem)->deleteDirectory($this->folder);
    }

    /**
     * @param  Application  $app
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [GemaDigitalServiceProvider::class];
    }

    /**
     * What Testbench settled before reading the variables above.
     *
     * @param  Application  $app
     */
    protected function resolveApplicationEnvironmentVariables($app): void
    {
        parent::resolveApplicationEnvironmentVariables($app);

        $app->detectEnvironment(fn (): string => env('APP_ENV'));
        (fn () => $this->isRunningInConsole = null)->call($app);
    }

    /**
     * After the providers' register() and before their boot().
     *
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $app->useStoragePath($this->folder.'/storage');

        $app->make('config')->set([
            'gemadigital.logs.file' => $this->folder.'/logs.json',
            'logging.default' => 'null',
            'view.compiled' => $this->folder.'/storage/framework/views',
        ]);

        if ($app->bound(DashboardReporter::class)) {
            $app->singleton(DashboardReporter::class, FakeDashboard::class);
        }
    }

    protected function putServerFile(string $content): void
    {
        file_put_contents($this->folder.'/logs.json', $content);
    }

    protected function dashboard(): FakeDashboard
    {
        $dashboard = $this->app->make(DashboardReporter::class);
        $this->assertInstanceOf(FakeDashboard::class, $dashboard);

        return $dashboard;
    }
}
