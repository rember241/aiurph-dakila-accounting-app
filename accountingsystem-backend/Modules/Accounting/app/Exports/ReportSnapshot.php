<?php

namespace Modules\Accounting\Exports;

use App\Support\BrowserSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Modules\Accounting\Services\CurrentTenantContext;
use Modules\Accounting\Services\LedgerCurrency;
use Modules\Users\Models\Company;
use Symfony\Component\HttpFoundation\Response;

final readonly class ReportSnapshot
{
    private const HEADER = 'X-Report-Version';
    public const UNCONFIRMED = 'Currency has not been confirmed. Amounts are shown in ledger units without conversion.';

    private function __construct(
        public string $companyName,
        private string $version,
        public ?string $currencyCode,
        public string $currencyReview,
    ) {}

    private static function capture(string $report, array $filters, array|Collection $data): self
    {
        $companyId = app(CurrentTenantContext::class)->companyId();
        $name = Company::findOrFail($companyId)->name;
        unset($filters['fileType']);
        ksort($filters);
        if (isset($filters['accountIds'])) {
            sort($filters['accountIds'], SORT_STRING);
        }

        // The declaration is immutable. Confirmation changes the snapshot even
        // when none of the accounting figures or filters have changed.
        $code = LedgerCurrency::confirmedCode($companyId);
        $review = $code === null ? self::UNCONFIRMED : "Amounts in $code";
        $payload = [$companyId, $name, $report, $filters, $data, $code, $review];

        return new self($name, hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)), $code, $review);
    }

    public static function response(string $report, array $filters, array|Collection $data, ?array $exportRows = null): JsonResponse
    {
        // A paginated drill-down may accompany an export of the entire account summary.
        $snapshot = self::capture($report, $filters, $exportRows ?? $data);

        return response()->json($data, headers: array_filter([
            self::HEADER => $snapshot->version,
            'X-Report-Currency-Status' => $snapshot->currencyCode === null ? 'unconfirmed' : 'confirmed',
            'X-Report-Currency-Code' => $snapshot->currencyCode,
            'X-Report-Currency-Review' => $snapshot->currencyCode === null ? $snapshot->currencyReview : null,
            'Cache-Control' => 'private, no-store',
        ]));
    }

    // Old direct-download clients do not have a submitted result to compare.
    public static function requested(): bool
    {
        return request()->hasHeader(self::HEADER);
    }

    public static function verify(string $report, array $filters, array|Collection $data): self
    {
        $snapshot = self::capture($report, $filters, $data);
        if ((BrowserSession::marked(request()) || self::requested())
            && request()->headers->all(self::HEADER) !== [$snapshot->version]) {
            abort(response()->json(['message' => 'Report changed. Generate it again before downloading.'], 409));
        }

        return $snapshot;
    }

    public static function download(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        if (self::requested()) {
            $response->headers->set(self::HEADER, request()->header(self::HEADER));
        }

        return $response;
    }
}
