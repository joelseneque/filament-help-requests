<?php

namespace Joelseneque\HelpRequests\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Joelseneque\HelpRequests\Enums\HelpRequestStatus;
use Joelseneque\HelpRequests\HelpRequests;
use Joelseneque\HelpRequests\Jobs\PushRequestOrder;
use Joelseneque\HelpRequests\Models\HelpRequest;

/**
 * The order feature requests are to be worked in, set by dragging the
 * Features tab and kept in `feature_position`.
 *
 * Only the ones still waiting (Open) have a place. One that is picked up or
 * finished leaves the queue, and one sent back to Open joins the bottom.
 * Positions may have gaps; a request's place is counted, never stored. Each
 * linked GitHub issue carries that place in its Order field.
 */
class RequestOrder
{
    public static function isOrdered(HelpRequest $request): bool
    {
        return ! $request->is_internal
            && $request->category !== null
            && $request->category === HelpRequests::orderedCategory();
    }

    /**
     * @param  Builder<HelpRequest>  $query
     * @return Builder<HelpRequest>
     */
    public static function waiting(Builder $query): Builder
    {
        $query
            ->where($query->qualifyColumn('category'), HelpRequests::orderedCategory())
            ->where($query->qualifyColumn('is_internal'), false)
            ->where($query->qualifyColumn('status'), HelpRequestStatus::Open);

        return HelpRequests::narrowOrder($query);
    }

    /**
     * Each waiting request's place, 1 first, keyed by request id.
     *
     * @return array<int, int>
     */
    public static function places(): array
    {
        if (HelpRequests::orderedCategory() === null) {
            return [];
        }

        return self::waiting(HelpRequest::query())
            ->orderByRaw('feature_position is null')
            ->orderBy('feature_position')
            ->orderBy('id')
            ->pluck('id')
            ->flip()
            ->map(fn (int $index): int => $index + 1)
            ->all();
    }

    /**
     * The next position at the bottom of the queue.
     */
    public static function bottom(): int
    {
        return (int) self::waiting(HelpRequest::query())->max('feature_position') + 1;
    }

    /**
     * Puts the given requests in this order, among the places they already
     * hold, so one that is not on screen keeps its own. The keys come from the
     * browser, so anything that is not waiting is ignored.
     *
     * @param  array<int|string>  $orderedKeys
     */
    public static function reorder(array $orderedKeys): void
    {
        DB::transaction(function () use ($orderedKeys): void {
            // Somebody else dragging at the same moment waits here.
            $before = self::waiting(HelpRequest::query())->lockForUpdate()->pluck('feature_position', 'id');
            $queue = array_keys(self::places());

            $moved = collect($orderedKeys)
                ->map(fn (int|string $key): int => (int) $key)
                ->unique()
                ->intersect($queue)
                ->values();

            // The whole queue is numbered again, which also mends gaps and ties.
            $places = array_keys(array_intersect($queue, $moved->all()));

            foreach ($places as $index => $place) {
                $queue[$place] = $moved[$index];
            }

            foreach ($queue as $index => $id) {
                if ($before[$id] !== $index + 1) {
                    HelpRequest::query()->whereKey($id)->toBase()->update(['feature_position' => $index + 1]);
                }
            }
        });

        PushRequestOrder::dispatch()->afterCommit();
    }
}
