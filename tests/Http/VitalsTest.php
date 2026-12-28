<?php

namespace GemaDigital\Tests\Http;

use GemaDigital\Logging\DashboardReporter;
use GemaDigital\Tests\TestCase;
use Orchestra\Testbench\Attributes\WithEnv;

class VitalsTest extends TestCase
{
    public function test_say_whether_the_errors_go_to_the_dashboard(): void
    {
        $this->getJson('vitals')->assertOk()->assertJson(['status' => true, 'errors' => true]);

        // The others are cached
        unlink($this->folder.'/logs.json');
        $this->getJson('vitals')->assertOk()->assertJson(['status' => true, 'errors' => false]);
    }

    #[WithEnv('LOG_DASHBOARD', 'false')]
    public function test_say_that_it_is_off(): void
    {
        $this->getJson('vitals')->assertOk()->assertJson(['errors' => false]);
    }

    public function test_work_in_an_app_without_the_provider(): void
    {
        $this->app->offsetUnset(DashboardReporter::class);

        $this->getJson('vitals')->assertOk()->assertJson(['errors' => false]);
    }

    public function test_the_page_for_browsers_still_works(): void
    {
        $this->get('vitals', ['Accept' => 'text/html'])->assertOk()->assertSee('<title>', false);
    }
}
