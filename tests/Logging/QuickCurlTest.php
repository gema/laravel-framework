<?php

namespace GemaDigital\Tests\Logging;

use GemaDigital\Logging\QuickCurl;
use GemaDigital\Tests\TestCase;
use GuzzleHttp\Exception\GuzzleException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

// Before any test runs, as PHP keeps to the function it found the first time
require_once __DIR__.'/../Fixtures/curl.php';

#[RequiresPhpExtension('curl')]
class QuickCurlTest extends TestCase
{
    public function test_does_not_wait_for_a_dns_that_does_not_answer(): void
    {
        if (! defined('CURLOPT_QUICK_EXIT')) {
            $this->markTestSkipped('This curl always waits for it.');
        }

        $GLOBALS['curl_setopt'] = [];

        try {
            // Nothing listens there
            QuickCurl::client()->post('http://127.0.0.1:1');
        } catch (GuzzleException) {
        }

        $this->assertSame([CURLOPT_QUICK_EXIT => true], $GLOBALS['curl_setopt']);
    }

    public function test_gives_up_on_a_server_that_does_not_answer(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $start = microtime(true);

        try {
            QuickCurl::client(['timeout' => 0.2])->post('http://'.stream_socket_get_name($server, false));
            $this->fail('It answered');
        } catch (GuzzleException) {
            $this->assertEqualsWithDelta(0.2, microtime(true) - $start, 0.5);
        }
    }
}
