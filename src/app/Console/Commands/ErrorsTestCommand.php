<?php

namespace GemaDigital\Console\Commands;

use GemaDigital\Logging\DashboardReporter;
use GemaDigital\Logging\ErrorPayload;
use Illuminate\Console\Command;
use Illuminate\Log\Events\MessageLogged;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class ErrorsTestCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'errors:test';

    /**
     * The console command description.
     */
    protected $description = 'Sends a test error to the dashboard, to check that this site\'s errors get there';

    /**
     * Execute the console command.
     */
    public function handle(DashboardReporter $reporter): int
    {
        if (! DashboardReporter::enabled()) {
            $this->error('Not sent: this site sends no errors, with LOG_DASHBOARD=false or as a '.app()->environment().' environment.');

            return self::FAILURE;
        }

        $target = $reporter->target();

        if ($target === null) {
            $file = config('gemadigital.logs.file', DashboardReporter::FILE);
            $this->error('Not sent: '.(@is_file($file) ? "$file has no URL and key that can be read" : "there is no $file").', nor LOG_DASHBOARD_URL and LOG_DASHBOARD_KEY in the .env.');

            return self::FAILURE;
        }

        $this->line("Sending to {$target['url']}, with the key from {$target['from']}...");

        try {
            $status = $reporter->post([ErrorPayload::error(new MessageLogged('error', 'Test error, sent with errors:test'))]);
        } catch (Throwable $e) {
            $this->error('Not sent: '.$e->getMessage());

            return self::FAILURE;
        }

        if ($status < 200 || $status > 299) {
            $this->error("Not sent: the dashboard answered $status ".(Response::$statusTexts[$status] ?? '').'.');

            return self::FAILURE;
        }

        $reporter->resume();
        $this->info('Sent.');

        return self::SUCCESS;
    }
}
