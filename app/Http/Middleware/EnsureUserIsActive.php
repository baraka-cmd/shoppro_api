<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user || !$user->canAccessApplication()) {
            $code = $user?->account_status === 'banned'
                ? 'ACCOUNT_BANNED'
                : ($user?->account_status === 'suspended' ? 'ACCOUNT_SUSPENDED' : 'ACCOUNT_INACTIVE');

            return response()->json([
                'success' => false,
                'message' => match ($code) {
                    'ACCOUNT_BANNED' => 'Ce compte est banni.',
                    'ACCOUNT_SUSPENDED' => 'Ce compte est temporairement suspendu.',
                    default => 'Ce compte est désactivé.',
                },
                'code' => $code,
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
