<?php

namespace GemaDigital\Logging;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Arr;
use Throwable;

/**
 * What the dashboard gets about a logged error. Never the request's body, headers, cookies, user or real URL, nor the
 * arguments of the functions in the trace.
 *
 * @phpstan-type Frame array{file: ?string, line: ?int, function: ?string}
 * @phpstan-type LoggedError array{level: string, count: int, class: ?string, message: string, file: ?string, line: ?int, function: ?string, trace: list<Frame>, context: object, host: ?string, method: ?string, route: ?string, job: ?string, command: ?string}
 */
class ErrorPayload
{
    /**
     * The dashboard refuses a body over 256 KB.
     */
    private const MAX_BYTES = 250_000;

    /**
     * The same for every occurrence of an error, whatever the ids and values in its message.
     */
    public static function key(MessageLogged $event): string
    {
        $exception = $event->context['exception'] ?? null;

        // A query has its values anywhere in the message
        $message = $exception instanceof QueryException ? $exception->getCode().$exception->getSql() : $event->message;

        return md5(implode('|', [
            $event->level,
            $exception instanceof Throwable ? $exception::class.$exception->getFile().$exception->getLine() : '',
            preg_replace(['/"[^"]*"|\'[^\']*\'|\?|[\w-]*\d[\w-]*/', '/#(?:[\s,()]*#)+/'], '#', substr($message, 0, 1000)),
        ]));
    }

    /**
     * @return LoggedError
     */
    public static function error(MessageLogged $event, ?Job $job = null): array
    {
        $exception = $event->context['exception'] ?? null;
        $exception = $exception instanceof Throwable ? $exception : null;

        [$file, $line, $calls] = $exception !== null
            ? [$exception->getFile(), $exception->getLine(), $exception->getTrace()]
            : self::caller();

        [$origin, $trace] = self::frames($file, $line, $calls);

        return [
            'level' => strtolower($event->level),
            'count' => 1,
            'class' => $exception !== null ? self::name($exception::class) : null,
            'message' => self::message($event->message, $exception),
            ...$origin,
            'trace' => $trace,
            'context' => (object) self::context($event->context),
            ...self::request(),
            'job' => $job !== null ? Scrubber::text((string) $job->resolveName(), 255) : null,
            'command' => $job === null ? self::command() : null,
        ];
    }

    /**
     * The body of the request to the dashboard. One that is too big loses traces first, then errors, from the last one.
     *
     * @param  non-empty-list<LoggedError>  $errors
     */
    public static function body(array $errors): string
    {
        // On Forge a site's folder has its name, which says which site it is even when APP_URL is wrong
        preg_match('#^/home/[^/]+/([^/]+)#', base_path(), $folder);

        $encode = fn (array $errors): string => (string) json_encode([
            'v' => 1,
            'app' => (string) config('app.name'),
            'url' => (string) config('app.url'),
            'env' => (string) app()->environment(),
            'site' => $folder[1] ?? null,
            'server' => (string) gethostname(),
            'php' => PHP_VERSION,
            'laravel' => app()->version(),
            'errors' => $errors,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        $body = $encode($errors);

        for ($last = count($errors) - 1; strlen($body) > self::MAX_BYTES && $last >= 0; $last--) {
            $errors[$last]['trace'] = [];
            $body = $encode($errors);
        }

        while (strlen($body) > self::MAX_BYTES && count($errors) > 1) {
            array_pop($errors);
            $body = $encode($errors);
        }

        return $body;
    }

    /**
     * The message as logged, with the exception's when it says something else.
     */
    private static function message(string $logged, ?Throwable $exception): string
    {
        $thrown = $exception?->getMessage() ?? '';
        $message = str_contains($logged, $thrown) ? $logged : ltrim("$logged: $thrown", ': ');

        // A failed query is also in the messages of the exceptions made from it, such as an error in a view
        for ($e = $exception; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof QueryException) {
                $message = str_replace($e->getMessage(), Scrubber::query($e), $message);
            }
        }

        $message = Scrubber::text($message, 2000);

        return $message !== '' ? $message : ($exception !== null ? self::name($exception::class) : '-');
    }

    /**
     * Where a message without an exception was logged, past the calls of the log itself.
     *
     * @return array{?string, ?int, list<array<string, mixed>>}
     */
    private static function caller(): array
    {
        $calls = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 100);
        $last = 0;

        while (preg_match('/^(?:GemaDigital\\\\(?:Logging\\\\|GemaDigitalServiceProvider$)|Illuminate\\\\(?:Log|Events|Support\\\\Facades)\\\\)/', $calls[$last + 1]['class'] ?? '') === 1) {
            $last++;
        }

        return [$calls[$last]['file'] ?? null, $calls[$last]['line'] ?? null, array_slice($calls, $last + 1)];
    }

    /**
     * The app's own code that led to it (or where it was thrown, when there is none) and the trace, from where it was
     * thrown up.
     *
     * @param  array<int, array<string, mixed>>  $calls  Each says which function was called, and from where
     * @return array{Frame, list<Frame>}
     */
    private static function frames(?string $file, ?int $line, array $calls): array
    {
        $calls = array_slice($calls, 0, 200);
        $origin = null;
        $frames = [];

        foreach ([['file' => $file, 'line' => $line], ...$calls] as $i => $call) {
            $frames[] = $frame = [
                'file' => isset($call['file']) ? self::file($call['file']) : null,
                'line' => $call['line'] ?? null,
                'function' => self::caption($calls[$i] ?? []),
            ];

            // The app's middleware are in the trace of every request, only passing it on
            if (($call['class'] ?? null) !== Pipeline::class && preg_match('#^(?!/|vendor/|\w+:|public/index\.php$|artisan$).#', $frame['file'] ?? '') === 1) {
                $origin ??= $frame;
            }
        }

        return [$origin ?? $frames[0], array_slice($frames, 0, 30)];
    }

    /**
     * A file from the app's folder on. The one of a compiled view is named after a hash that changes with each release:
     * the view it comes from is written at its end.
     */
    private static function file(string $file): string
    {
        if (preg_match('#[/\\\\][0-9a-f]{32,40}\.php$#', $file) === 1) {
            $end = (string) @file_get_contents($file, offset: max(0, (int) @filesize($file) - 1000));

            $file = preg_match('#/\*\*PATH (.+) ENDPATH\*\*/#', $end, $view) === 1 ? $view[1] : $file;
        }

        return mb_strcut(str_replace('\\', '/', Scrubber::path($file)), 0, 255);
    }

    /**
     * The function a call is to. Closures have the line they are on in their name since PHP 8.4, which would make them
     * new ones after each deploy.
     *
     * @param  array<string, mixed>  $call
     */
    private static function caption(array $call): ?string
    {
        $function = $call['function'] ?? '';

        if (in_array($function, ['', 'include', 'include_once', 'require', 'require_once'], true)) {
            return null;
        }

        if (str_starts_with($function, '{closure:')) {
            return self::name(preg_replace('/:\d+(?=\})/', '', Scrubber::path($function)) ?? '{closure}');
        }

        // PHP 8.3 has the closure's namespace before it
        return self::name((isset($call['class']) ? $call['class'].'::' : '').preg_replace('/^.*\\\\(?=\{closure\}$)/', '', $function));
    }

    /**
     * A name without the path that comes with the anonymous classes in it.
     */
    private static function name(string $name): string
    {
        return mb_strcut(preg_replace('/\0[^$]*\$[0-9a-f]+/', '', $name) ?? '', 0, 255);
    }

    /**
     * @param  array<array-key, mixed>  $context
     * @return array<string, scalar|null>
     */
    private static function context(array $context): array
    {
        // Laravel adds the signed-in user's id to every exception
        unset($context['exception'], $context['userId']);

        $values = [];
        foreach (array_slice($context, 0, 20, true) as $key => $value) {
            $values[Scrubber::text((string) $key, 100)] = match (true) {
                $value === null, is_bool($value) => $value,
                Scrubber::isPrivate((string) $key) => '***',
                is_int($value), is_float($value) => Scrubber::text((string) $value, 200) === (string) $value ? $value : '***',
                is_string($value) => Scrubber::text($value, 200),
                $value instanceof BackedEnum => $value->value,
                $value instanceof DateTimeInterface => $value->format(DATE_ATOM),
                is_array($value) => 'array('.count($value).')',
                default => self::name(get_debug_type($value)),
            };
        }

        return $values;
    }

    /**
     * @return array{host: ?string, method: ?string, route: ?string}
     */
    private static function request(): array
    {
        $request = app()->runningInConsole() || ! app()->bound('request') ? null : request();

        return [
            // Symfony refuses the made-up hosts and methods of some bots
            'host' => rescue(fn (): ?string => $request?->getHost(), null, false),
            'method' => rescue(fn (): ?string => $request?->method(), null, false),
            'route' => $request?->route()?->uri(),
        ];
    }

    /**
     * The artisan command that is running, without its arguments.
     */
    private static function command(): ?string
    {
        $arguments = app()->runningInConsole() ? (array) ($_SERVER['argv'] ?? []) : [];

        if (basename((string) array_shift($arguments)) !== 'artisan') {
            return null;
        }

        return Arr::first($arguments, fn (string $argument): bool => ! str_starts_with($argument, '-'));
    }
}
