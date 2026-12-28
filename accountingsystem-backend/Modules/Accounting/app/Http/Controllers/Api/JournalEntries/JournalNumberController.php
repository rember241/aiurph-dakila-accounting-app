<?php

namespace Modules\Accounting\Http\Controllers\Api\JournalEntries;

use App\Http\Controllers\Controller;
use Modules\Accounting\Http\Requests\JournalEntries\DestroyJournalNumberRequest;
use Modules\Accounting\Http\Requests\JournalNumbers\IndexJournalNumberRequest;
use Modules\Accounting\Http\Requests\JournalNumbers\StoreJournalNumberRequest;
use Modules\Accounting\Http\Requests\JournalNumbers\UpdateJournalNumberRequest;
use Modules\Accounting\Http\Resources\JournalNumbers\IndexJournalNumberResource;
use Modules\Accounting\Http\Resources\JournalNumbers\StoreJournalNumberResource;
use Modules\Accounting\Http\Resources\JournalNumbers\UpdateJournalNumberResource;
use Modules\Accounting\Services\JournalNumberManagementService;

class JournalNumberController extends Controller
{
    public function __construct(private readonly JournalNumberManagementService $numbers) {}

    public function index(IndexJournalNumberRequest $request)
    {
        $parameters = $request->validated();
        $query = $this->numbers->listing();
        if (($parameters['is_paginated'] ?? true) === false) {
            return IndexJournalNumberResource::collection($query->where('status', 'active')->orderBy('name')->get());
        }

        $numbers = $query
            ->when(isset($parameters['search']), function ($query) use ($parameters) {
                $query->where(fn ($query) => $query->whereLike('name', "%{$parameters['search']}%")
                    ->orWhereLike('prefix', "%{$parameters['search']}%"));
            })
            ->when($parameters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($parameters['reset_interval'] ?? null, fn ($query, $interval) => $query->where('reset_interval', $interval))
            ->orderBy($parameters['sort'] ?? 'name', $parameters['order'] ?? 'asc')
            ->orderBy('id')
            ->paginate($parameters['per_page'] ?? 10);

        return IndexJournalNumberResource::collection($numbers);
    }

    public function store(StoreJournalNumberRequest $request)
    {
        return (new StoreJournalNumberResource($this->numbers->save($request->validated())))
            ->response()->setStatusCode(201);
    }

    public function update(UpdateJournalNumberRequest $request, string $journalNumber)
    {
        return new UpdateJournalNumberResource($this->numbers->save($request->validated(), $journalNumber));
    }

    public function destroy(DestroyJournalNumberRequest $request, string $journalNumber)
    {
        $this->numbers->delete($journalNumber);

        return response()->json(['message' => 'Journal number deleted successfully']);
    }
}
