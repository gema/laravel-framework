<?php

namespace GemaDigital\Tests\Logging;

use GemaDigital\Logging\Scrubber;
use GemaDigital\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ScrubberTest extends TestCase
{
    #[DataProvider('privateTexts')]
    public function test_hides_what_is_private(string $text, string $expected): void
    {
        $this->assertSame($expected, Scrubber::text($text, 2000));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function privateTexts(): array
    {
        return [
            'an email' => ['No user ana.silva+shop@example.com here', 'No user *** here'],
            'an email with accents' => ['No user joão@exâmple.pt here', 'No user *** here'],
            'an email in a URL' => ['No page /users/ana%40example.com', 'No page /users/***'],
            'phones' => ['Call +351 912 345 678 or 912345678, or (912) 345-678', 'Call *** or ***, or (***'],
            'a tax number' => ['NIF 123456789 is taken', 'NIF *** is taken'],
            'a card' => ['Card 4111 1111 1111 1111 refused', 'Card *** refused'],
            'an address on the network' => ['Blocked 83.240.12.7', 'Blocked ***'],
            'a URL with a password' => ['Failed: ftp://ana:abc@files.example.com/a', 'Failed: ftp://***@files.example.com/a'],
            'a URL with a query' => ['GET https://api.example.com/v1/orders?token=abc&page=2 failed', 'GET https://api.example.com/v1/orders?*** failed'],
            'a header' => ['Sent Authorization: Bearer abc.def-ghi and more', 'Sent Authorization: *** *** and more'],
            'secrets by name' => ['token: abc, api_key=def; password = "g h i"', 'token: ***, api_key=***; password = ***'],
            'secrets by name in Portuguese' => ['Palavra-passe: hunter2; senha: abc, nova_senha=def', 'Palavra-passe: ***; senha: ***, nova_senha=***'],
            'a secret by its looks' => ['Key 51H8xYzAbCdEfGhIjKlMnOp was refused', 'Key *** was refused'],
            'a hash' => ['No file 5d41402abc4b2a76b9719d911017c592', 'No file ***'],
            'JSON' => ['Got {"name":"Ana \"Nita\" Silva","password":"a b","order":5}', 'Got {"name":***,"password":***,"order":5}'],
            'JSON inside JSON' => ['Got {"body":"{\"first_name\":\"Ana Silva\",\"order\":5}"}', 'Got {"body":"{\"first_name\":***,\"order\":5}"}'],
            'an object in JSON' => ['Got {"address":{"street":"Rua A, 3","zip":"4000-123"},"order":5}', 'Got {"address":***,"order":5}'],
            'a list in JSON' => ['Got {"names":["Ana, Rui","a \"]\" b",{"c":[1]}],"order":5}', 'Got {"names":***,"order":5}'],
            'an object in JSON inside JSON' => ['Got {"body":"{\"user\":{\"age\":30,\"tags\":[\"a}b\"]},\"order\":5}"}', 'Got {"body":"{\"user\":***,\"order\":5}"}'],
            'an object that was cut' => ['Got {"order":5,"user":{"age":30,"address":{"street":"Rua A (truncated...)', 'Got {"order":5,"user":***'],
            'a query string' => ['Got first_name=Ana&order=5', 'Got first_name=***&order=5'],
            'var_export()' => ["Got array (\n  'name' => 'Ana Silva',\n  'order' => 5,\n)", "Got array (\n  'name' => ***,\n  'order' => 5,\n)"],
            'an array in var_export()' => ["Got array (\n  'user' => \n  array (\n    'age' => 30,\n  ),\n  'order' => 5,\n)", "Got array (\n  'user' => \n  ***,\n  'order' => 5,\n)"],
            'objects in var_export()' => [
                "Got (object) array(\n  'user' => (object) array(\n    'age' => 30,\n  ),\n  'card' => \\App\\Card::__set_state(array(\n    'type' => 'debit',\n  )),\n  'order' => 5,\n)",
                "Got (object) array(\n  'user' => ***,\n  'card' => ***,\n  'order' => 5,\n)",
            ],
            'print_r()' => ["Got Array\n(\n    [name] => Ana Silva\n    [order] => 5\n)", "Got Array\n(\n    [name] => ***\n    [order] => 5\n)"],
            'an array in print_r()' => [
                "Got Array\n(\n    [user] => Array\n        (\n            [age] => 30\n        )\n\n    [order] => 5\n)",
                "Got Array\n(\n    [user] => ***\n\n    [order] => 5\n)",
            ],
            'objects in print_r()' => [
                "Got App\\Order Object\n(\n    [name:protected] => Ana Silva\n    [card:App\\Order:private] => App\\Card Object\n        (\n            [type] => debit\n        )\n\n    [order] => 5\n)",
                "Got App\\Order Object\n(\n    [name:protected] => ***\n    [card:App\\Order:private] => ***\n\n    [order] => 5\n)",
            ],
            'a stack trace in the text' => ["It broke\nStack trace:\n#0 app/a.php(12): login('Ana Silva')\n#1 {main}", 'It broke'],
            'a query in the text' => [
                'Retrying: SQLSTATE[HY000] [2002] Connection refused (Connection: mysql, Host: db, Port: 3306, Database: shop, SQL: select * from users where name = Ana)',
                'Retrying: SQLSTATE[HY000] [2002] Connection refused',
            ],
        ];
    }

    public function test_hides_the_keys_of_known_services(): void
    {
        // Made here, as GitHub refuses a push with one that looks real
        foreach (['sk_live_', 'pk_test_', 'rk_live_', 'whsec_', 'ghp_', 'gho_', 'ghs_', 'ghu_', 'github_pat_', 'glpat-', 'xoxb-', 'xoxp-', 'AKIA', 'ASIA', 'AIza', 'sk-', 'sk-proj-', 'SG.'] as $start) {
            $this->assertSame('Key *** was refused', Scrubber::text("Key $start".str_repeat('A', 16).' was refused', 2000), $start);
        }
    }

    #[DataProvider('otherTexts')]
    public function test_keeps_the_rest(string $text): void
    {
        $this->assertSame($text, Scrubber::text($text, 2000));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function otherTexts(): array
    {
        return [
            'the names of keys' => ['Undefined array key "email"'],
            'the names of properties' => ['Attempt to read property "name" on null'],
            'the names of variables' => ['Undefined variable $password'],
            'the names of classes' => ['Target class [App\Http\Controllers\Api\V2\S3ToEC2TransferController] does not exist.'],
            'the names of files' => ['Migration 2024_01_01_000000_create_users_table failed in app/Services/Orders.php:88'],
            'sentences' => ['Your name: too long. The session token mismatch. A resenha: 5 linhas'],
            'what looks like the key of a service' => ['No sk-fading-circle for the task-force-of-the-whole-region in ASIA_PACIFIC_NORTHEAST, MSG.of-the-whole-region'],
            'dates' => ['From 2026-12-25 10:00:00 to 25-12-2026 10:00, at 2026-12-25T10:00:00.123456Z'],
            'short numbers' => ['Order 1234567 failed 3 times, HTTP 500'],
            'versions' => ['Needs vite@8.0.0 and laravel/framework@v13.49.0'],
            'the size of the memory' => ['Allowed memory size of 134217728 bytes exhausted (tried to allocate 20480 bytes)'],
            'this very server' => ['Connection refused [tcp://127.0.0.1:6379]'],
            'whether a password was used' => ['Access denied (using password: YES)'],
        ];
    }

    #[DataProvider('paths')]
    public function test_paths_start_at_the_apps_folder(string $path, string $expected): void
    {
        $this->app->setBasePath('/home/forge/shop.example.com/releases/20261225');

        $this->assertSame("include($expected): Failed to open stream", Scrubber::text("include($path): Failed to open stream", 2000));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function paths(): array
    {
        return [
            'this release' => ['/home/forge/shop.example.com/releases/20261225/app/Orders.php', 'app/Orders.php'],
            'another release' => ['/home/forge/shop.example.com/releases/20261224/app/Orders.php', 'app/Orders.php'],
            'the link to the current one' => ['/home/forge/shop.example.com/current/app/Orders.php', 'app/Orders.php'],
            'what releases share' => ['/home/forge/shop.example.com/storage/logs/laravel.log', 'storage/logs/laravel.log'],
            'somewhere else' => ['/home/forge/blog.example.com/app/Orders.php', '/home/forge/blog.example.com/app/Orders.php'],
        ];
    }

    public function test_the_path_of_a_serialized_closure_goes_without_its_code(): void
    {
        $path = "laravel-serializable-closure://function () {\n    return match (true) {default => 1 ?:2} . 'Ana Silva';\n}";

        $this->assertSame('laravel-serializable-closure', Scrubber::path($path));
        $this->assertSame(
            'App\{closure:laravel-serializable-closure:3}(): Argument #1 must be of type int, called in app/a.php on line 8',
            Scrubber::path("App\\{closure:$path:3}(): Argument #1 must be of type int, called in app/a.php on line 8"),
        );
        $this->assertSame(
            'total(): Argument #1 must be of type int, called in laravel-serializable-closure on line 3 and defined in app/a.php:8',
            Scrubber::path("total(): Argument #1 must be of type int, called in $path on line 3 and defined in app/a.php:8"),
        );
    }

    public function test_knows_the_keys_of_private_values(): void
    {
        foreach (['email', 'userEmail', 'password_confirmation', 'accessToken', 'X-Api-Key', 'firstName', 'nome', 'telemóvel', 'novaSenha', 'palavra-passe', 'palavra_passe', 'palavrapasse', 'n_contribuinte', 'user_id', 'userID', 'DB_PASSWORD', 'NIF', 'ip'] as $key) {
            $this->assertTrue(Scrubber::isPrivate($key), $key);
        }

        foreach (['order', 'filename', 'tokenizer', 'path', 'status', 'monkey', 'description', 'shipping', 'MAPNameless', '0'] as $key) {
            $this->assertFalse(Scrubber::isPrivate($key), $key);
        }
    }

    public function test_a_long_text_takes_no_longer_and_is_cut(): void
    {
        // Without a limit PHP gives up on it, and then nothing of it would go
        foreach (['a-', 'a.', '1.', '"', 'password'] as $piece) {
            $this->assertSame(2000, mb_strlen(Scrubber::text(str_repeat($piece, 500_000), 2000)), $piece);
        }
    }

    public function test_a_text_that_is_not_utf_8_is_still_read(): void
    {
        $this->assertSame('Caf? of ***', Scrubber::text("Caf\xE9 of ana@example.com", 2000));
    }
}
