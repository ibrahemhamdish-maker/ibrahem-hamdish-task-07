<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('api');

        if (! $user || ! $user->is_active) {
            // Blacklist a valid token when its account has been deactivated.
            auth('api')->logout();

            return response()->json([
                'success' => false,
                'message' => 'هذا الحساب غير نشط.',
                'errors' => [],
            ], 403);
        }

        return $next($request);
    }
}
