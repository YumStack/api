<?php

namespace App\Http\Middleware;

use App\Services\BuildAssetGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureBuildAssetsAvailable
{
    public function __construct(private readonly BuildAssetGuard $guard) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->method(), ['GET', 'HEAD'], true)) {
            return $next($request);
        }

        $missing = $this->guard->missingAssets();
        if ($missing !== []) {
            return response()
                ->view('build-unavailable', ['missing' => array_slice($missing, 0, 5)], Response::HTTP_SERVICE_UNAVAILABLE)
                ->header('Cache-Control', 'no-store, private');
        }

        return $next($request);
    }
}
