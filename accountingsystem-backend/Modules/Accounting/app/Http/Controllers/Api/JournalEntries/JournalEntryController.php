<?php

namespace Modules\Accounting\Http\Controllers\Api\JournalEntries;

use App\Services\FinancialCommands\FinancialCommandService;
use Illuminate\Http\JsonResponse;
use Modules\Accounting\Http\Requests\JournalEntries\FetchEntryForEditRequest;
use Modules\Accounting\Http\Requests\JournalEntries\IndexJournalEntryRequest;
use Modules\Accounting\Http\Requests\JournalEntries\JournalEntryActionRequest;
use Modules\Accounting\Http\Requests\JournalEntries\StoreJournalEntryRequest;
use Modules\Accounting\Http\Requests\JournalEntries\UpdateJournalEntryRequest;
use Modules\Accounting\Http\Resources\JournalEntries\FetchEntryForEditResource;
use Modules\Accounting\Http\Resources\JournalEntries\IndexJournalEntryResource;
use Modules\Accounting\Http\Resources\JournalEntries\PostEntryResource;
use Modules\Accounting\Http\Resources\JournalEntries\StoreJournalEntryResource;
use Modules\Accounting\Http\Resources\JournalEntries\UpdateJournalEntryResource;
use Modules\Accounting\Http\Resources\JournalEntries\VoidEntryResource;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Accounting\Services\JournalEntries\JournalEntryCommandService;
use Modules\Accounting\Services\JournalEntries\JournalEntryQueryService;
use Modules\Accounting\Services\JournalEntries\JournalVersion;

class JournalEntryController
{
    public function __construct(
        private readonly JournalEntryCommandService $journalEntryCommandService,
        private readonly JournalEntryQueryService $journalEntryQueryService,
        private readonly FinancialCommandService $commands,
    ) {}

    public function index(IndexJournalEntryRequest $request): JsonResponse
    {
        $journalEntries = $this->journalEntryQueryService->paginate($request->validated());

        return IndexJournalEntryResource::collection($journalEntries)->response();
    }

    public function show(string $journalEntry): IndexJournalEntryResource
    {
        return new IndexJournalEntryResource($this->journalEntryQueryService->find($journalEntry));
    }

    /**
     * Retrieve the specified entry for editing.
     *
     * @param  FetchEntryForEditRequest  $request  Used to check if the user requesting the entry is authorized to edit it
     * @return FetchEntryForEditResource
     */
    public function fetchEntryForEdit(FetchEntryForEditRequest $request, JournalEntry $journalEntry)
    {
        return new FetchEntryForEditResource($this->journalEntryQueryService->forEdit($journalEntry));
    }

    public function store(StoreJournalEntryRequest $request): JsonResponse
    {
        $payload = $request->command();

        return $this->commands->run($request, 'journal.create', $payload,
            fn () => response()->json((new StoreJournalEntryResource($this->journalEntryCommandService->create($payload)))->resolve(), 201));
    }

    public function update(UpdateJournalEntryRequest $request, JournalEntry $journalEntry)
    {
        $payload = $request->command();
        $version = JournalVersion::fromRequest($request);
        $identity = ['entry' => $journalEntry->id, 'draft' => $payload];
        if ($version !== null) {
            $identity['version'] = $version;
        }

        return $this->commands->run($request, 'journal.update', $identity,
            fn () => response()->json(new UpdateJournalEntryResource($this->journalEntryCommandService->update($payload, $journalEntry, $version))));
    }

    /**
     * Update an entry's status to "posted"
     */
    public function postEntry(JournalEntryActionRequest $request, JournalEntry $journalEntry)
    {
        $version = JournalVersion::fromRequest($request);
        $identity = ['entry' => $journalEntry->id];
        if ($version !== null) {
            $identity['version'] = $version;
        }

        return $this->commands->run($request, 'journal.post', $identity,
            fn () => response()->json(new PostEntryResource($this->journalEntryCommandService->post($journalEntry, $version))));
    }

    /**
     * Update an entry's status to "void"
     */
    public function voidEntry(JournalEntryActionRequest $request, JournalEntry $journalEntry)
    {
        $version = JournalVersion::fromRequest($request);
        $identity = ['entry' => $journalEntry->id];
        if ($version !== null) {
            $identity['version'] = $version;
        }

        return $this->commands->run($request, 'journal.void', $identity,
            fn () => response()->json(new VoidEntryResource($this->journalEntryCommandService->void($journalEntry, $version))));
    }
}
