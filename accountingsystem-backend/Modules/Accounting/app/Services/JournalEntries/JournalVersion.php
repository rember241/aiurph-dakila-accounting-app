<?php

namespace Modules\Accounting\Services\JournalEntries;

use App\Support\BrowserSession;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Models\JournalEntries\JournalEntry;

final class JournalVersion
{
    public static function fromRequest(Request $request): ?string
    {
        if (! BrowserSession::marked($request) && ! $request->headers->has('X-Journal-Version')) {
            return null;
        }

        $values = $request->headers->all('X-Journal-Version');
        if (count($values) !== 1 || ! is_string($values[0]) || ! preg_match('/\A[a-f0-9]{64}\z/', $values[0])) {
            throw ValidationException::withMessages([
                'X-Journal-Version' => 'Provide one lowercase 64-character hexadecimal journal version.',
            ]);
        }

        return $values[0];
    }

    /** Use raw persisted values, not rounded resource amounts or mutable setup labels. */
    public static function of(JournalEntry $entry): string
    {
        $content = static function (Model $model): array {
            $values = $model->getRawOriginal();
            unset($values['created_at'], $values['updated_at']);
            if (is_float($values['amount'] ?? null) && ! is_finite($values['amount'])) {
                // SQLite can store infinities. Keep them distinct without sending invalid JSON.
                $values['amount'] = ['nonfinite' => (string) $values['amount']];
            }
            ksort($values);

            return $values;
        };

        return hash('sha256', json_encode([
            $content($entry),
            $entry->journalItems->map($content)->values()->all(),
        ], JSON_THROW_ON_ERROR));
    }
}
