<?php

namespace GemaDigital\Tests\Fixtures;

use Closure;
use GemaDigital\Logging\DashboardReporter;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * The reporter, with a dashboard that keeps what it gets and answers what the test says.
 */
class FakeDashboard extends DashboardReporter
{
    /**
     * @var list<RequestInterface>
     */
    public array $requests = [];

    /**
     * What the last request was sent with.
     *
     * @var array<string, mixed>
     */
    public array $options = [];

    /**
     * The status it answers, or a function that returns one.
     *
     * @var int|Closure(): int
     */
    public int|Closure $answer = 204;

    /**
     * Whether the draw for when it can't keep count comes out.
     */
    public bool $drawn = true;

    protected function drawn(): bool
    {
        return $this->drawn;
    }

    protected function client(): Client
    {
        return new Client(['handler' => HandlerStack::create(function (RequestInterface $request, array $options): PromiseInterface {
            $this->requests[] = $request;
            $this->options = $options;

            return Create::promiseFor(new Response($this->answer instanceof Closure ? ($this->answer)() : $this->answer));
        })]);
    }

    /**
     * What each request had, or one of them.
     *
     * @return array<mixed>
     */
    public function reports(?int $index = null): array
    {
        $reports = array_map(fn (RequestInterface $request): array => json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR), $this->requests);

        return $index === null ? $reports : $reports[$index];
    }

    /**
     * Every error it got.
     *
     * @return list<array<string, mixed>>
     */
    public function errors(): array
    {
        return array_merge(...array_column($this->reports(), 'errors'));
    }
}
