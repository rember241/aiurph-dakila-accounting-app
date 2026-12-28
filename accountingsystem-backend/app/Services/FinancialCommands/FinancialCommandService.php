<?php

namespace App\Services\FinancialCommands;

use App\Support\BrowserSession;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;
use LogicException;

final class FinancialCommandService
{
    /**
     * Authorize the active company, operation and resource BEFORE every call, including replays.
     * Supply validated scalar/array data with resource IDs, not the entire request. Normalize
     * domain values (e.g. decimals) in the caller. List order matters; map order does not.
     *
     * @param  Closure(): JsonResponse  $perform  Same-connection writes and scoped JSON only; no secrets, cookies or header-dependent results.
     */
    public function run(Request $request, string $operation, array $payload, Closure $perform, bool $repeatableRead = false): JsonResponse
    {
        $browser = BrowserSession::marked($request);
        if ($conflict = BrowserSession::actorConflict($request, required: $browser && $request->headers->has('Idempotency-Key'))) {
            return $conflict;
        }

        if (! $request->headers->has('Idempotency-Key')) {
            // The companion browser and migrated integrations must never fall back
            // to an unprotected write if the command key is stripped in transit.
            if ($repeatableRead || $browser || config('financial_commands.require_keys')) {
                throw ValidationException::withMessages([
                    'Idempotency-Key' => 'Send a unique transaction key and reuse it for an unchanged retry.',
                ]);
            }

            return $perform();
        }

        $keys = $request->headers->all('Idempotency-Key');
        if (count($keys) !== 1 || ! preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $keys[0])) {
            throw ValidationException::withMessages([
                'Idempotency-Key' => 'Provide a single key of 1–128 letters, digits, dots, underscores, colons or hyphens.',
            ]);
        }

        $company = $request->attributes->get('company_id') ?? $request->attributes->get('tenant_id');
        $actor = $request->user()?->getAuthIdentifier();
        abort_unless(is_string($company) && Str::isUuid($company) && filled($actor), 403);

        if ($browser && $request->headers->all('X-Company-ID') !== [$company]) {
            return BrowserSession::companyConflict();
        }

        $scope = ['company_id' => strtolower($company), 'key_hash' => hash('sha256', $keys[0])];
        $fingerprint = hash('sha256', json_encode(
            [$scope, (string) $actor, $operation, $this->normalize($payload)],
            JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION
        ));

        try {
            return DB::transaction(function () use ($scope, $fingerprint, $perform, $repeatableRead): JsonResponse {
                if ($repeatableRead && DB::getDriverName() === 'pgsql') {
                    // Advisory reviews need one snapshot for both evidence and
                    // decision. Choose it before even the receipt gets inserted.
                    if (DB::transactionLevel() === 1) {
                        DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                    } elseif (! app()->runningUnitTests()) {
                        throw new LogicException('A snapshot command must own its outer transaction.');
                    }
                }
                $receipts = DB::table('financial_command_receipts')->where($scope);

                // PostgreSQL waits on the unique key. At READ COMMITTED a separate SELECT
                // sees the winner's commit; if it rolled back our insert wins instead.
                // Under REPEATABLE READ a concurrent commit can raise 40001, in
                // which case Laravel retries the whole transaction, receipt first.
                if (! $receipts->insertOrIgnore($scope)) {
                    return $this->replay($receipts->value('encrypted_result'), $fingerprint);
                }

                $response = $perform();
                if ($response instanceof JsonResponse && ! $response->isSuccessful()) {
                    throw new HttpResponseException($response);
                }
                if (! $response instanceof JsonResponse || ! in_array($response->getStatusCode(), [200, 201], true)) {
                    throw new LogicException('Expected a completed JSON financial command.');
                }

                $body = $response->getContent();
                if ($response->headers->getCookies() || ! json_validate($body)) {
                    throw new LogicException('Only plain JSON financial results can be replayed.');
                }

                $encrypted = Crypt::encryptString(json_encode([
                    'fingerprint' => $fingerprint,
                    'status' => $response->getStatusCode(),
                    'body' => $body,
                ], JSON_THROW_ON_ERROR));
                if ($receipts->update(['encrypted_result' => $encrypted]) !== 1) {
                    throw new LogicException('Could not save financial command result.');
                }

                return $response;
            }, $repeatableRead ? 3 : 1);
        } catch (HttpResponseException $exception) {
            if ($exception->getResponse() instanceof JsonResponse) {
                return $exception->getResponse();
            }

            throw $exception;
        }
    }

    private function replay(?string $encrypted, string $fingerprint): JsonResponse
    {
        try {
            $result = $encrypted === null ? null : json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            $result = null;
        }

        // An unreadable receipt still reserves the key. Never repeat the write.
        if (! is_string($result['fingerprint'] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/', $result['fingerprint'])
            || ! in_array($result['status'] ?? null, [200, 201], true)
            || ! is_string($result['body'] ?? null) || ! json_validate($result['body'])) {
            return response()->json([
                'code' => 'financial_command_replay_unavailable',
                'message' => 'The saved result is unavailable. Keep the same idempotency key and verify the transaction in the register before any new attempt.',
            ], 503);
        }

        if (! hash_equals($result['fingerprint'], $fingerprint)) {
            return response()->json(['message' => 'Idempotency key already used for a different request.'], 409);
        }

        return JsonResponse::fromJsonString($result['body'], $result['status']);
    }

    private function normalize(array $values): array
    {
        $list = array_is_list($values);
        if (! $list) {
            ksort($values, SORT_STRING);
        }
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = $this->normalize($value);
            } elseif ($value !== null && ! is_scalar($value)) {
                throw new LogicException('Financial command inputs must be scalar, null or arrays.');
            }
        }

        return [$list, $values];
    }
}
