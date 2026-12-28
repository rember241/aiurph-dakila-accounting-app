<?php

namespace Modules\Accounting\Exports;

use App\Support\BrowserSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Modules\Accounting\Services\CurrentTenantContext;
use Modules\Users\Models\Company;
use Symfony\Component\HttpFoundation\Response;

final readonly class ReportSnapshot
{
    private const HEADER = 'X-Report-Version';

    private function __construct(
        public string $companyName,
        private string $version,
        public ?string $currencyReview,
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

        // The Free journal has no historical currency field. Keep this qualification
        // on the submitted result and its exports, even if the display currency changes.
        $review = 'Ledger currency is unverified. Amounts are in ledger units without conversion.';
        $payload = [$companyId, $name, $report, $filters, $data, $review];

        return new self($name, hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)), $review);
    }

    public static function response(string $report, array $filters, array|Collection $data, ?array $exportRows = null): JsonResponse
    {
        // A paginated drill-down may accompany an export of the entire account summary.
        $snapshot = self::capture($report, $filters, $exportRows ?? $data);

        return response()->json($data, headers: array_filter([
            self::HEADER => $snapshot->version,
            'X-Report-Currency-Review' => $snapshot->currencyReview,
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
