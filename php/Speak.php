<?php

declare(strict_types=1);

namespace Helper;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The panel's API always speaks English. What is said about a log is for the person who reads it. */
final class Speak
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale((string) ($request->user()->language ?? 'en'));

        return $next($request);
    }
}
