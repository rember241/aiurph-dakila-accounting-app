<?php

namespace Modules\Users\Http\Controllers\Api;

use App\Support\BrowserSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class AppearanceController
{
    public function __invoke(Request $request): JsonResponse
    {
        if ($conflict = BrowserSession::actorConflict($request, required: true)) {
            return $conflict;
        }

        if ($request->query->count() || array_diff(array_keys($request->all()), ['theme_mode'])) {
            throw ValidationException::withMessages(['theme_mode' => 'Send only your appearance choice.']);
        }

        $mode = $request->validate(['theme_mode' => ['required', 'string', 'in:light,dark,system']])['theme_mode'];
        $updated = $request->user()->newQuery()->whereKey($request->user()->getKey())
            ->where('status', 'active')->update(['theme_mode' => $mode]);
        abort_unless($updated === 1, 403);

        return response()->json(['data' => ['theme_mode' => $mode]], headers: ['Cache-Control' => 'private, no-store']);
    }
}
