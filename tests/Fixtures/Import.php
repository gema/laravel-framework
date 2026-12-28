<?php

namespace GemaDigital\Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * A job that ends well or throws, after running others inside it.
 */
class Import implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<object>  $inside
     */
    public function __construct(private string $name, private bool $fails = false, private array $inside = []) {}

    public function handle(): void
    {
        foreach ($this->inside as $job) {
            dispatch_sync($job);
        }

        Log::error("Logged by $this->name");

        throw_if($this->fails, new RuntimeException("Thrown by $this->name"));
    }

    public function displayName(): string
    {
        return $this->name;
    }
}
