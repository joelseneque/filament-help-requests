<?php

namespace Joelseneque\HelpRequests\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Joelseneque\HelpRequests\Models\HelpRequest;
use Joelseneque\HelpRequests\Services\GitHubIssueService;

/**
 * Puts each feature request's place on its GitHub issue. It works out what
 * differs when it runs, so a second one behind it finds nothing left to do.
 */
class PushRequestOrder implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public int $tries = 10;

    public int $maxExceptions = 3;

    public int $backoff = 60;

    /**
     * @param  int|null  $dateChangedFor  A request being worked on whose due date moved.
     * @param  array{repository: string, number: int}|null  $deletedIssue  The issue of a request that was deleted.
     */
    public function __construct(
        public ?int $dateChangedFor = null,
        public ?array $deletedIssue = null,
    ) {}

    /**
     * Two at once would write an older order over a newer one.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('help-requests-order'))->releaseAfter(15)->expireAfter(330)];
    }

    public function handle(GitHubIssueService $github): void
    {
        if (! $github->isConfigured()) {
            return;
        }

        $github->pushOrders();

        if ($this->deletedIssue !== null) {
            $github->clearOrder($this->deletedIssue['repository'], $this->deletedIssue['number']);
        }

        $request = $this->dateChangedFor === null ? null : HelpRequest::query()->find($this->dateChangedFor);

        if ($request !== null) {
            $github->pushTargetDate($request);
        }
    }
}
