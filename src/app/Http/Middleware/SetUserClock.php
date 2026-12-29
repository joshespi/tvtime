<?php

namespace App\Http\Middleware;

use App\Support\UserClock;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Puts the request on the signed-in user's clock; guests get the app's default zone. */
class SetUserClock
{
    public function __construct(private readonly UserClock $clock) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->clock->setUser($request->user());

        return $next($request);
    }
}
