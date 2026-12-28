<?php

namespace GemaDigital\Logging;

use CurlHandle;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\CurlFactoryInterface;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\EasyHandle;
use GuzzleHttp\HandlerStack;
use Psr\Http\Message\RequestInterface;

/**
 * Guzzle with timeouts that also hold when the DNS doesn't answer. Curl gives up on time but, unless told not to, waits
 * for the lookup to end, which takes the system some 10 seconds. Guzzle has no option for it, and refuses curl's own.
 */
class QuickCurl implements CurlFactoryInterface
{
    private CurlFactory $factory;

    public function __construct()
    {
        $this->factory = new CurlFactory(1);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public static function client(array $options = []): Client
    {
        // Since PHP 8.3, with curl 7.87
        if (defined('CURLOPT_QUICK_EXIT')) {
            $options['handler'] = HandlerStack::create(new CurlHandler(['handle_factory' => new self]));
        }

        return new Client($options);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function create(RequestInterface $request, array $options): EasyHandle
    {
        $easy = $this->factory->create($request, $options);

        if ($easy->handle instanceof CurlHandle) {
            curl_setopt($easy->handle, CURLOPT_QUICK_EXIT, true);
        }

        return $easy;
    }

    public function release(EasyHandle $easy): void
    {
        $this->factory->release($easy);
    }
}
