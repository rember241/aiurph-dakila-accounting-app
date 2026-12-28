<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class BrowserSession
{
    /** Presence opts into browser safeguards even if a proxy combines repeated headers. */
    public static function marked(Request $request): bool
    {
        return $request->headers->has('X-Browser-Session');
    }

    public static function companyConflict(): JsonResponse
    {
        return response()->json(['message' => 'The active company changed. Reload before continuing.'], 409, [
            'X-Session-Changed' => '1',
        ]);
    }

    /** The header asserts the authenticated identity. It never selects or authorizes a user. */
    public static function actorConflict(Request $request, bool $required = false): ?JsonResponse
    {
        if (! $required && ! $request->headers->has('X-Actor-ID')) {
            return null;
        }

        $actor = $request->user()?->getAuthIdentifier();
        if ($actor !== null && $request->headers->all('X-Actor-ID') === [(string) $actor]) {
            return null;
        }

        return response()->json(['message' => 'The signed-in user changed. Reload before submitting.'], 409, [
            'X-Session-Changed' => '1',
        ]);
    }
}
