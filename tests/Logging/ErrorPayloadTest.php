<?php

namespace GemaDigital\Tests\Logging;

use Exception;
use GemaDigital\Logging\ErrorPayload;
use GemaDigital\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ItemNotFoundException;
use Illuminate\View\ViewException;
use Laravel\SerializableClosure\SerializableClosure;
use Monolog\Level;
use Orchestra\Testbench\Attributes\WithEnv;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use Throwable;

class ErrorPayloadTest extends TestCase
{
    private const FILE = 'tests/Logging/ErrorPayloadTest.php';

    protected function setUp(): void
    {
        parent::setUp();

        // This package as an app, whose code is in tests/
        $this->app->setBasePath(dirname(__DIR__, 2));
    }

    public function test_an_exception_says_where_it_was_thrown_without_the_arguments(): void
    {
        $ignored = (string) ini_set('zend.exception_ignore_args', '0');

        try {
            $this->import('the argument');
        } catch (RuntimeException $e) {
        } finally {
            ini_set('zend.exception_ignore_args', $ignored);
        }

        $this->assertSame(['the argument'], $e->getTrace()[0]['args'] ?? null);

        $error = $this->error('It broke', ['exception' => $e], 'critical');
        $frame = ['file' => self::FILE, 'line' => $e->getLine(), 'function' => self::class.'::import'];
        $this->assertSame(['critical', 1, RuntimeException::class, 'It broke'], [$error['level'], $error['count'], $error['class'], $error['message']]);
        $this->assertSame($frame, array_intersect_key($error, $frame));
        $this->assertSame($frame, $error['trace'][0]);
        $this->assertStringNotContainsString('the argument', (string) json_encode($error));
    }

    private function import(string $argument): never
    {
        throw new RuntimeException('It broke');
    }

    public function test_an_exception_in_a_package_points_at_the_app(): void
    {
        try {
            $line = __LINE__ + 1;
            collect()->firstOrFail();
        } catch (ItemNotFoundException $e) {
        }

        $error = $this->error('', ['exception' => $e]);

        $this->assertSame([self::FILE, $line, self::class.'::'.__FUNCTION__], [$error['file'], $error['line'], $error['function']]);
        $this->assertSame('vendor/laravel/framework/src/Illuminate/Collections/Collection.php', $error['trace'][0]['file']);
        $this->assertSame('Illuminate\Support\Collection::firstOrFail', $error['trace'][0]['function']);
    }

    public function test_a_message_points_at_where_it_was_logged(): void
    {
        $line = __LINE__ + 1;
        Log::error('No lines');
        $this->app->terminate();

        $error = $this->dashboard()->errors()[0];
        $frame = ['file' => self::FILE, 'line' => $line, 'function' => self::class.'::'.__FUNCTION__];
        $this->assertNull($error['class']);
        $this->assertSame($frame, array_intersect_key($error, $frame));
        $this->assertSame($frame, $error['trace'][0]);
    }

    /**
     * @param  list<array<string, mixed>>  $calls
     * @param  array{string, int, ?string}  $expected
     */
    #[DataProvider('traces')]
    public function test_points_at_the_apps_own_code(string $file, array $calls, array $expected): void
    {
        $this->app->setBasePath('/home/forge/shop.example.com');

        $error = $this->error('It broke', ['exception' => $this->thrownAt($file, $calls)]);

        $this->assertSame($expected, [$error['file'], $error['line'], $error['function']]);
        $this->assertCount(count($calls) + 1, $error['trace']);
    }

    /**
     * @return array<string, array{string, list<array<string, mixed>>, array{string, int, ?string}}>
     */
    public static function traces(): array
    {
        $app = '/home/forge/shop.example.com';
        $package = "$app/vendor/acme/pay/src/Client.php";

        return [
            'in the app, called by a package' => [
                "$app/app/Services/Orders.php",
                [['file' => $package, 'line' => 20, 'class' => 'App\Services\Orders', 'function' => 'create']],
                ['app/Services/Orders.php', 10, 'App\Services\Orders::create'],
            ],
            'in a package, called by the app' => [
                $package,
                [
                    ['file' => "$app/app/Services/Orders.php", 'line' => 20, 'class' => 'Acme\Client', 'function' => 'post'],
                    ['file' => "$app/app/Http/Controllers/OrderController.php", 'line' => 30, 'class' => 'App\Services\Orders', 'function' => 'create'],
                ],
                ['app/Services/Orders.php', 20, 'App\Services\Orders::create'],
            ],
            'only in packages' => [
                $package,
                [['file' => $package, 'line' => 20, 'class' => 'Acme\Client', 'function' => 'post']],
                ['vendor/acme/pay/src/Client.php', 10, 'Acme\Client::post'],
            ],
            'after a middleware that passed the request on' => [
                $package,
                [
                    ['file' => "$app/app/Http/Middleware/Locale.php", 'line' => 20, 'class' => Pipeline::class, 'function' => 'Illuminate\Pipeline\{closure}'],
                    ['file' => "$app/public/index.php", 'line' => 30, 'function' => 'handle'],
                ],
                ['vendor/acme/pay/src/Client.php', 10, Pipeline::class.'::{closure}'],
            ],
            'in a command of a package' => [
                $package,
                [['file' => "$app/artisan", 'line' => 20, 'function' => 'handle']],
                ['vendor/acme/pay/src/Client.php', 10, 'handle'],
            ],
            'in a file outside the app' => [
                '/usr/share/php/Acme.php',
                [['file' => "$app/app/Services/Orders.php", 'line' => 20, 'function' => 'acme']],
                ['app/Services/Orders.php', 20, null],
            ],
        ];
    }

    /**
     * @param  array<string, string>  $call
     */
    #[DataProvider('functions')]
    public function test_functions_keep_their_name_after_a_deploy(array $call, ?string $expected): void
    {
        $this->app->setBasePath('/home/forge/shop.example.com/releases/20261225');

        $exception = $this->thrownAt(base_path('app/Services/Orders.php'), [$call]);

        $this->assertSame($expected, $this->error('It broke', ['exception' => $exception])['function']);
    }

    /**
     * @return array<string, array{array<string, string>, ?string}>
     */
    public static function functions(): array
    {
        $release = '/home/forge/shop.example.com/releases/20261225';

        return [
            'a method' => [['class' => 'App\Orders', 'function' => 'create'], 'App\Orders::create'],
            'a function' => [['function' => 'App\total'], 'App\total'],
            'a file' => [['function' => 'require'], null],
            'a closure' => [['class' => 'App\Orders', 'function' => '{closure:App\Orders::create():88}'], '{closure:App\Orders::create()}'],
            'a closure in another' => [['class' => 'App\Orders', 'function' => '{closure:{closure:App\Orders::create():88}:90}'], '{closure:{closure:App\Orders::create()}}'],
            'a closure in a file' => [['function' => "{closure:$release/routes/web.php:12}"], '{closure:routes/web.php}'],
            'a closure in PHP 8.3' => [['class' => 'App\Orders', 'function' => 'App\{closure}'], 'App\Orders::{closure}'],
            'an anonymous class' => [['class' => "App\\Orders@anonymous\0$release/app/Orders.php:12$0", 'function' => 'create'], 'App\Orders@anonymous::create'],
        ];
    }

    public function test_a_long_trace_is_cut(): void
    {
        $package = ['file' => base_path('vendor/acme/pay/src/Client.php'), 'line' => 20, 'function' => 'acme'];
        $exception = $this->thrownAt($package['file'], [...array_fill(0, 50, $package), ['file' => base_path('app/Services/Orders.php')] + $package]);

        $error = $this->error('It broke', ['exception' => $exception]);

        $this->assertCount(30, $error['trace']);
        $this->assertSame('app/Services/Orders.php', $error['file']);
    }

    public function test_an_error_in_a_view_points_at_the_view_and_not_at_the_compiled_one(): void
    {
        $this->app->setBasePath($this->folder);
        mkdir($this->folder.'/views');
        file_put_contents($this->folder.'/views/orders.blade.php', '{{ nothing() }}');
        View::addLocation($this->folder.'/views');
        Route::get('orders', fn () => view('orders'));

        $this->get('orders')->assertInternalServerError();

        $error = $this->dashboard()->errors()[0];
        $this->assertSame(ViewException::class, $error['class']);
        $this->assertSame('Call to undefined function nothing() (View: views/orders.blade.php)', $error['message']);
        $this->assertSame(['views/orders.blade.php', 'views/orders.blade.php'], [$error['file'], $error['trace'][0]['file']]);
    }

    /**
     * As in cached routes and queued closures: the file PHP says they are in is their code.
     */
    #[TestWith([1, 'It broke'], 'thrown in it')]
    #[TestWith(['a', 'must be of type int, string given, called in '.self::FILE.' on line '], 'called wrongly')]
    public function test_a_closure_that_was_serialized_goes_without_its_code(mixed $argument, string $message): void
    {
        $closure = unserialize(serialize(new SerializableClosure(function (int $order): void {
            throw new RuntimeException($order === 1 ? 'It broke' : 'Ana Silva');
        })))->getClosure();

        try {
            $closure($argument);
        } catch (Throwable $e) {
        }

        $this->assertStringContainsString('Ana Silva', $e->getFile());

        $error = $this->error($e->getMessage(), ['exception' => $e]);
        $this->assertStringContainsString($message, $error['message']);
        $this->assertSame(['laravel-serializable-closure', 'laravel-serializable-closure'], [$error['file'], $error['trace'][0]['file']]);
        $this->assertStringNotContainsString('Ana Silva', (string) json_encode($error));
    }

    #[DataProvider('messages')]
    public function test_the_message_is_the_logged_one_and_the_exceptions(string $logged, ?string $thrown, string $expected): void
    {
        $context = $thrown !== null ? ['exception' => new RuntimeException($thrown)] : [];

        $this->assertSame($expected, $this->error($logged, $context)['message']);
    }

    /**
     * @return array<string, array{string, ?string, string}>
     */
    public static function messages(): array
    {
        return [
            'only one' => ['Import failed', null, 'Import failed'],
            'both' => ['Import failed', 'Disk full', 'Import failed: Disk full'],
            'twice the same' => ['Disk full', 'Disk full', 'Disk full'],
            'one in the other' => ['Import failed (Disk full)', 'Disk full', 'Import failed (Disk full)'],
            'an exception without one' => ['', '', RuntimeException::class],
            'none' => ['', null, '-'],
            'private in either' => ['No user ana@example.com', 'Bad token: abc', 'No user ***: Bad token: ***'],
            'too long' => [str_repeat('é', 3000), null, str_repeat('é', 2000)],
        ];
    }

    /**
     * @param  list<mixed>  $bindings
     */
    #[DataProvider('queries')]
    public function test_a_query_goes_without_its_values_nor_the_server(string $driver, string $sql, array $bindings, string $message, string $expected): void
    {
        config(["database.connections.$driver.driver" => $driver]);
        $exception = new QueryException($driver, $sql, $bindings, new PDOException($message), ['driver' => $driver, 'host' => 'db.example.com', 'port' => 3306, 'database' => 'shop']);

        $this->assertSame($expected, $this->error($exception->getMessage(), ['exception' => $exception])['message']);
    }

    /**
     * @return array<string, array{string, string, list<mixed>, string, string}>
     */
    public static function queries(): array
    {
        return [
            'a duplicate in MySQL, with quotes in it' => [
                'mysql', 'insert into `users` (`name`) values (?)', ["Ana 'Nita' Reis"],
                "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'Ana 'Nita' Reis' for key 'users.name_unique'",
                "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '***' for key 'name_unique' (insert into users (name) values (?))",
            ],
            'values in the query itself' => [
                'mysql', 'select * from `users` where `name` = "Ana Silva" or `name` = \'D\\\'Arc\' or `a` = ?', [1],
                "SQLSTATE[42S22]: Column not found: 1054 Unknown column 'a' in 'where clause'",
                "SQLSTATE[42S22]: Column not found: 1054 Unknown column 'a' in 'where clause' (select * from users where name = *** or name = *** or a = ?)",
            ],
            'the name of the database' => [
                'mysql', 'select * from `orders`', [],
                "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'shop.orders' doesn't exist",
                "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'orders' doesn't exist (select * from orders)",
            ],
            'the name of the database, in a foreign key' => [
                'mysql', 'delete from `orders`', [],
                'SQLSTATE[23000]: 1451 Cannot delete a parent row: a foreign key constraint fails (`shop`.`lines`, CONSTRAINT `lines_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`))',
                'SQLSTATE[23000]: 1451 Cannot delete a parent row: a foreign key constraint fails (`lines`, CONSTRAINT `lines_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`)) (delete from orders)',
            ],
            'the user and the address' => [
                'mysql', 'select * from `orders`', [],
                "SQLSTATE[HY000] [1045] Access denied for user 'forge'@'10.0.0.5' (using password: YES)",
                "SQLSTATE[HY000] [1045] Access denied for user '***'@'***' (using password: YES) (select * from orders)",
            ],
            'the name of the server' => [
                'mysql', 'select * from `orders`', [],
                'SQLSTATE[HY000] [2002] php_network_getaddresses: getaddrinfo for db.example.com failed: Name or service not known',
                'SQLSTATE[HY000] [2002] php_network_getaddresses: getaddrinfo for *** failed: Name or service not known (select * from orders)',
            ],
            'a duplicate in PostgreSQL' => [
                'pgsql', 'insert into "users" ("name") values (?)', ['Ana Silva'],
                "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"users_name_unique\"\nDETAIL:  Key (name)=(Ana Silva) already exists.",
                'SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "users_name_unique" (insert into users (name) values (?))',
            ],
            'a wrong value in PostgreSQL' => [
                'pgsql', 'select * from "orders" where "id" = ?', ['Ana'],
                "SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type bigint: \"Ana\"\nCONTEXT:  unnamed portal parameter $1 = '...'",
                'SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type bigint: "***" (select * from orders where id = ?)',
            ],
            'a PostgreSQL that does not answer' => [
                'pgsql', 'select * from "orders"', [],
                'SQLSTATE[08006] [7] connection to server at "db.example.com" (10.0.0.5), port 5432 failed: Connection refused',
                'SQLSTATE[08006] [7] connection to server at *** (***), port 5432 failed: Connection refused (select * from orders)',
            ],
            'SQLite' => [
                'sqlite', 'insert into "users" ("name") values (?)', ['Ana Silva'],
                'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: users.name',
                'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: users.name (insert into users (name) values (?))',
            ],
        ];
    }

    public function test_a_query_that_failed_in_a_view_goes_without_its_values(): void
    {
        $query = new QueryException('mysql', 'select * from `users` where `name` = ?', ['Ana Silva'], new PDOException('SQLSTATE[HY000] [2002] Connection refused'), ['host' => 'db.example.com', 'database' => 'shop']);
        $exception = new ViewException($query->getMessage().' (View: '.base_path('views/users.blade.php').')', previous: $query);

        $this->assertStringContainsString('Ana Silva', $exception->getMessage());
        $this->assertSame(
            'SQLSTATE[HY000] [2002] Connection refused (select * from users where name = ?) (View: views/users.blade.php)',
            $this->error($exception->getMessage(), ['exception' => $exception])['message'],
        );
    }

    public function test_a_query_is_the_same_error_whatever_its_values(): void
    {
        $keys = array_map(function (string $name): string {
            $query = new QueryException('mysql', 'insert into `users` (`name`) values (?)', [$name], new PDOException("Duplicate entry '$name'"));

            return ErrorPayload::key(new MessageLogged('error', $query->getMessage(), ['exception' => $query]));
        }, ['Ana Silva', "Joana d'Arc", 'Rui']);

        $this->assertCount(1, array_unique($keys));
    }

    public function test_the_context_has_only_simple_values_and_none_that_are_private(): void
    {
        $context = $this->error('It broke', [
            'exception' => new RuntimeException('It broke'),
            'userId' => 12,
            'order' => 123,
            'total' => 9.5,
            'paid' => false,
            'coupon' => null,
            'reason' => 'Sent to ana@example.com',
            'email' => 'ana',
            'nif' => 123,
            'number' => 912345678,
            'lines' => [1, 2],
            'client' => new stdClass,
            'severity' => Level::Error,
            'at' => now(),
        ])['context'];

        $this->assertSame([
            'order' => 123,
            'total' => 9.5,
            'paid' => false,
            'coupon' => null,
            'reason' => 'Sent to ***',
            'email' => '***',
            'nif' => '***',
            'number' => '***',
            'lines' => 'array(2)',
            'client' => 'stdClass',
            'severity' => 400,
            'at' => '2026-12-25T10:00:00+00:00',
        ], (array) $context);
    }

    public function test_a_long_context_is_cut(): void
    {
        $context = (array) $this->error('It broke', array_fill(0, 30, str_repeat('é', 300)))['context'];

        $this->assertCount(20, $context);
        $this->assertSame(200, mb_strlen($context[0]));
    }

    public function test_the_signed_in_user_is_never_sent(): void
    {
        Event::listen(MessageLogged::class, fn (MessageLogged $event) => $this->assertSame(4321, $event->context['userId']));
        Route::get('orders', fn () => throw new RuntimeException('It broke'));

        $this->actingAs(new GenericUser(['id' => 4321, 'name' => 'Ana Silva']))->get('orders')->assertInternalServerError();

        $this->assertSame([], $this->dashboard()->errors()[0]['context']);
    }

    public function test_a_request_to_a_made_up_host_is_sent_without_it(): void
    {
        $this->app->instance('request', Request::create('/', 'PUT', server: ['HTTP_HOST' => 'a b']));

        $error = $this->error('It broke');

        $this->assertSame([null, 'PUT', null], [$error['host'], $error['method'], $error['route']]);
    }

    #[WithEnv('APP_RUNNING_IN_CONSOLE', 'true')]
    public function test_a_command_goes_without_its_arguments(): void
    {
        $arguments = $_SERVER['argv'];
        $_SERVER['argv'] = ['/home/forge/shop.example.com/artisan', '--env=production', 'users:import', 'ana@example.com'];

        try {
            $error = $this->error('It broke');
        } finally {
            $_SERVER['argv'] = $arguments;
        }

        $this->assertSame(['users:import', null, null, null, null], [$error['command'], $error['job'], $error['host'], $error['method'], $error['route']]);
    }

    public function test_the_body_is_json_as_the_dashboard_reads_it(): void
    {
        $this->app->setBasePath('/var/www/shop');

        $body = ErrorPayload::body([$this->error("Não há linhas em a/b\xFF")]);

        $this->assertStringContainsString('"site":null', $body);
        $this->assertStringContainsString('"message":"Não há linhas em a/b?"', $body);
        $this->assertStringContainsString('"context":{}', $body);
    }

    public function test_a_body_too_big_for_the_dashboard_loses_traces_and_then_errors_from_the_last_one(): void
    {
        $error = $this->error('It broke');
        $error['trace'] = array_fill(0, 30, ['file' => str_repeat('a', 255), 'line' => 1, 'function' => str_repeat('b', 255)]);
        $body = ErrorPayload::body(array_fill(0, 20, $error));
        $traces = array_map(count(...), array_column(json_decode($body, true)['errors'], 'trace'));

        $this->assertLessThan(256 * 1024, strlen($body));
        $this->assertCount(20, $traces);
        $this->assertSame([30, 0], [$traces[0], $traces[19]]);

        $error['message'] = str_repeat('😀', 2000);
        $error['context'] = (object) array_fill(0, 20, str_repeat('😀', 200));
        $body = ErrorPayload::body(array_fill(0, 20, $error));
        $errors = json_decode($body, true)['errors'];

        $this->assertLessThan(256 * 1024, strlen($body));
        $this->assertGreaterThan(5, count($errors));
        $this->assertSame([], $errors[0]['trace']);
    }

    /**
     * What goes about something logged.
     *
     * @param  array<array-key, mixed>  $context
     * @return array<string, mixed>
     */
    private function error(string $message, array $context = [], string $level = 'error'): array
    {
        return ErrorPayload::error(new MessageLogged($level, $message, $context));
    }

    /**
     * An exception from line 10 of a file, after those calls.
     *
     * @param  list<array<string, mixed>>  $calls
     */
    private function thrownAt(string $file, array $calls): RuntimeException
    {
        $exception = new RuntimeException('It broke');

        foreach (['file' => $file, 'line' => 10, 'trace' => $calls] as $property => $value) {
            (new ReflectionProperty(Exception::class, $property))->setValue($exception, $value);
        }

        return $exception;
    }
}
