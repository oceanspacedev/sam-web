<?php

namespace App\Http\Middleware;

use App\Models\HelpdeskToken;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateHelpdesk
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = HelpdeskToken::findUsable((string) $request->bearerToken()) ?? throw new AuthenticationException;

        // Once a minute is enough to show that the connection is alive.
        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->save();
        }

        return $next($request);
    }
}
