<?php

namespace GemaDigital\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class VitalsController extends Controller
{
    public function __invoke(Request $request): JsonResponse|Response
    {
        $data = Cache::remember('app:vitals', 300, fn (): array => [
            'status' => true,
            'app' => config('app.name'),
            'laravel' => (int) explode('.', app()->version())[0],
            'php' => (float) (PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION),
            'database' => $this->checkDb(),
            'storage' => $this->checkStorage(),
            'timestamp' => now()->toIso8601String(),
        ]);

        // A browser gets a page, like Laravel's /up. Anything else gets the JSON, also with Accept */* (curl,
        // monitors) or none: only a client that asks for HTML before JSON gets the page. Apps that route here
        // without the service provider (dont-discover) have no gemadigital views: they keep the JSON
        $response = $request->prefers(['json', 'html']) === 'html' && view()->exists('gemadigital::vitals')
            ? response()->view('gemadigital::vitals', ['vitals' => $data])
            : response()->json($data);

        // One URL, two formats: caches keep them apart
        return $response->setVary('Accept');
    }

    private function checkDb(): bool
    {
        try {
            DB::connection()->getPdo();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function checkStorage(): float
    {
        $path = storage_path('app');
        $free = @disk_free_space($path);
        $total = @disk_total_space($path);

        return $total ? round((($total - $free) / $total), 2) : 0;
    }
}
