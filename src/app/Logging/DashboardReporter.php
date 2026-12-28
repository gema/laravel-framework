<?php

namespace GemaDigital\Logging;

use GuzzleHttp\Client;
use Illuminate\Cache\FileStore;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Log\Events\MessageLogged;
use RuntimeException;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Throwable;

/**
 * Sends the errors an app logs to a dashboard too, besides its log channels. It runs on every site, so it must not be
 * noticed: the errors wait in memory until the response is out, and nothing that fails in here gets to the app or to
 * its log (GemaDigitalServiceProvider has the listeners, which swallow it).
 *
 * An app can bind its own to deliver them another way, with a different post().
 *
 * @phpstan-import-type LoggedError from ErrorPayload
 *
 * @phpstan-type State array{minute: int, requests: int, paused: int, seen: array<string, int>, untold: array<string, int>, sending: array<string, int>}
 */
class DashboardReporter
{
    /**
     * The dashboard's URL and key, for every site on the server: {"url": "...", "key": "..."}.
     */
    public const FILE = '/etc/gemadigital/logs.json';

    private const LEVELS = ['error', 'critical', 'alert', 'emergency'];

    /**
     * Different errors in one request to the dashboard, the most it takes.
     */
    private const MAX_ERRORS = 20;

    /**
     * Requests to the dashboard in a minute: a site where every error is different leaves room for the server's others.
     */
    private const MAX_REQUESTS = 60;

    /**
     * Seconds without trying again after the dashboard fails.
     */
    private const PAUSE = 300;

    /**
     * Seconds until a request to the dashboard is over for sure.
     */
    private const SENDING = 3;

    /**
     * Errors whose count is kept between requests.
     */
    private const MAX_COUNTS = 500;

    /**
     * @var array<string, LoggedError>
     */
    private array $errors = [];

    /**
     * The queued jobs that are running, each started by the one before it.
     *
     * @var list<Job>
     */
    private array $jobs = [];

    private int $sentAt = 0;

    private bool $busy = false;

    /**
     * Whether errors go to the dashboard, once the server has its URL and key: LOG_DASHBOARD turns it off, and local
     * and test environments never send.
     */
    public static function enabled(): bool
    {
        return filter_var(config('gemadigital.logs.dashboard', true), FILTER_VALIDATE_BOOL)
            && ! app()->environment('local', 'testing');
    }

    /**
     * The dashboard's URL and key, and where they come from: the app's .env or, without them there, the server's file.
     * The file is read each time, as a queue worker outlives a change of key, and stays out of the config, which
     * config:cache writes to the app's folder.
     *
     * @return array{url: string, key: string, from: string}|null
     */
    public function target(): ?array
    {
        $from = '.env';
        $target = config('gemadigital.logs');

        if (! is_array($target) || empty($target['url']) || empty($target['key'])) {
            $from = config('gemadigital.logs.file', self::FILE);
            // Quiet about a path outside open_basedir or a file it can't read
            $target = @is_file($from) ? json_decode((string) @file_get_contents($from), true) : null;
        }

        $url = $target['url'] ?? null;
        $key = $target['key'] ?? null;

        return is_string($url) && is_string($key) && trim($url) !== '' && trim($key) !== ''
            ? ['url' => trim($url), 'key' => trim($key), 'from' => $from]
            : null;
    }

    /**
     * Keeps a logged error, to send it later.
     */
    public function record(MessageLogged $event): void
    {
        // Busy when the error is from here
        if ($this->busy || ! in_array(strtolower($event->level), self::LEVELS, true) || $this->target() === null) {
            return;
        }

        // Laravel's for when PHP is ending. Out of memory, it takes a bit more of it to tell so
        if (($event->context['exception'] ?? null) instanceof FatalError && str_starts_with($event->message, 'Allowed memory size of ')) {
            @ini_set('memory_limit', (string) (memory_get_usage(true) + 32 * 1024 * 1024));
        }

        $this->busy = true;

        try {
            $key = ErrorPayload::key($event);

            if (isset($this->errors[$key])) {
                $this->errors[$key]['count']++;
            } elseif (count($this->errors) < self::MAX_ERRORS) {
                $this->errors[$key] = ErrorPayload::error($event, end($this->jobs) ?: null);
            }
        } finally {
            $this->busy = false;
        }

        $this->tick();
    }

    /**
     * In the console no response is waiting, and a command can take hours or never end: the first error goes at once,
     * and those after it once a minute.
     */
    public function tick(): void
    {
        if (app()->runningInConsole() && now()->getTimestamp() - $this->sentAt >= 60) {
            $this->flush();
        }
    }

    public function jobStarted(Job $job): void
    {
        $this->jobs[] = $job;
    }

    public function jobFinished(): void
    {
        array_pop($this->jobs);
    }

    /**
     * Between two jobs of a queue worker. Only here is a failed one over, as it's logged after its last event.
     */
    public function betweenJobs(): void
    {
        $this->jobs = [];
        $this->tick();
    }

    /**
     * Once the response is out. A job that failed in the request is over with it: in Octane others follow it here.
     */
    public function requestEnded(): void
    {
        $this->jobs = [];
        $this->flush();
    }

    /**
     * Sends the errors that are waiting.
     */
    public function flush(): void
    {
        if ($this->busy || $this->errors === []) {
            return;
        }

        $this->busy = true;
        [$errors, $this->errors, $this->sentAt] = [$this->errors, [], now()->getTimestamp()];

        try {
            $due = $this->due($errors);

            if ($due !== []) {
                $this->sent($due, $this->send(array_values($due)));
            }
        } finally {
            $this->busy = false;
        }
    }

    /**
     * Posts the errors and returns the status of the answer; without one it throws.
     *
     * @param  non-empty-list<LoggedError>  $errors
     */
    public function post(array $errors): int
    {
        $target = $this->target() ?? throw new RuntimeException('there is no dashboard to send to');

        // Guzzle itself, as the Http facade has the app's middleware, events and fakes
        return $this->client()->post($target['url'], [
            'headers' => [
                'Authorization' => 'Bearer '.$target['key'],
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
            'body' => ErrorPayload::body($errors),
            'connect_timeout' => 1,
            'timeout' => 2,
            'http_errors' => false,
            'allow_redirects' => false,
        ])->getStatusCode();
    }

    /**
     * Ends the pause after a failure, if there is one.
     */
    public function resume(): void
    {
        $this->sent([], true);
    }

    protected function client(): Client
    {
        return QuickCurl::client();
    }

    /**
     * About one time in twenty.
     */
    protected function drawn(): bool
    {
        return random_int(1, 20) === 1;
    }

    /**
     * @param  non-empty-list<LoggedError>  $errors
     */
    private function send(array $errors): bool
    {
        // The response is out already, unless the app ended with exit()
        if (! app()->runningInConsole() && function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        try {
            $status = $this->post($errors);

            return $status >= 200 && $status < 300;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Counts the errors and picks the ones to send now: the 1st, 2nd, 4th, 8th... of each in a minute, standing for
     * those since the last one sent. So an error on every request only takes a few requests a minute.
     *
     * @param  array<string, LoggedError>  $errors
     * @return array<string, LoggedError>
     */
    private function due(array $errors): array
    {
        $now = now()->getTimestamp();
        $state = $this->state();

        if ($state['minute'] !== intdiv($now, 60)) {
            $state = ['minute' => intdiv($now, 60), 'requests' => 0, 'seen' => []] + $state;
        }

        foreach ($errors as $key => $error) {
            $before = $state['seen'][$key] ?? 0;
            $state['seen'][$key] = $before + $error['count'];
            $state['untold'][$key] = $errors[$key]['count'] = $error['count'] + ($state['untold'][$key] ?? 0);

            // Not at the next power of two yet, or the last one is still on its way: when the dashboard hangs, each
            // would keep another of PHP's workers
            if (($before > 0 && $state['seen'][$key] < 2 ** strlen(decbin($before))) || $now < ($state['sending'][$key] ?? 0)) {
                unset($errors[$key]);
            }
        }

        if ($now < $state['paused'] || $state['requests'] >= self::MAX_REQUESTS) {
            $errors = [];
        }

        if ($errors !== []) {
            $state['requests']++;
            $state['untold'] = array_diff_key($state['untold'], $errors);
            $state['sending'] = array_fill_keys(array_keys($errors), $now + self::SENDING) + $state['sending'];
            // After a pause only one finds out whether the dashboard is back, and the others wait for it
            $state['paused'] = $state['paused'] > 0 ? $now + self::SENDING : 0;
        }

        // When it can't be kept nothing else limits this, not even the pause. It's often a full disk, which fails every
        // request: each would wait for a dashboard that is down
        return $this->save($state) || $this->drawn() ? $errors : [];
    }

    /**
     * Notes how it went. After a failure nothing goes for a while, and what didn't get there counts the next time.
     *
     * @param  array<string, LoggedError>  $errors
     */
    private function sent(array $errors, bool $arrived): void
    {
        $state = $this->state();
        $state['sending'] = array_diff_key($state['sending'], $errors);
        $state['paused'] = $arrived ? 0 : now()->getTimestamp() + self::PAUSE;

        foreach ($arrived ? [] : $errors as $key => $error) {
            $state['untold'][$key] = $error['count'] + ($state['untold'][$key] ?? 0);
        }

        $this->save($state);
    }

    /**
     * What the site sent, which its requests, jobs and commands all share.
     *
     * @return State
     */
    private function state(): array
    {
        /** @var State|null $state */
        $state = rescue(fn (): mixed => $this->store()->get('gemadigital:errors'), null, false);

        return ($state ?? []) + ['minute' => 0, 'requests' => 0, 'paused' => 0, 'seen' => [], 'untold' => [], 'sending' => []];
    }

    /**
     * @param  State  $state
     */
    private function save(array $state): bool
    {
        foreach (['seen', 'untold', 'sending'] as $counts) {
            $state[$counts] = array_slice($state[$counts], -self::MAX_COUNTS, null, true);
        }

        return rescue(fn (): bool => $this->store()->put('gemadigital:errors', $state, 3600), false, false);
    }

    /**
     * The file cache, whichever the app uses: that one may be what is failing.
     */
    private function store(): FileStore
    {
        return new FileStore(new Filesystem, storage_path('framework/cache/data'));
    }
}
