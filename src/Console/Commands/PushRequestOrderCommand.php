<?php

namespace Joelseneque\HelpRequests\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Joelseneque\HelpRequests\Enums\HelpRequestStatus;
use Joelseneque\HelpRequests\HelpRequests;
use Joelseneque\HelpRequests\Jobs\PushRequestOrder;
use Joelseneque\HelpRequests\Models\HelpRequest;
use Joelseneque\HelpRequests\Services\GitHubIssueService;

/**
 * Safety net for {@see PushRequestOrder}, and the
 * way to fill in existing issues once the organisation has an Order field.
 */
class PushRequestOrderCommand extends Command
{
    protected $signature = 'help-requests:push-order {--dates : Also send the due date of the requests being worked on}';

    protected $description = 'Put the order of the feature requests on their GitHub issues';

    public function handle(GitHubIssueService $github): int
    {
        if (HelpRequests::orderedCategory() === null || ! $github->isConfigured()) {
            $this->info('Ordering is off or GitHub is not configured. Nothing to send.');

            return self::SUCCESS;
        }

        if ($github->orderField($github->settings()->githubRepository(), fresh: true) === null) {
            $this->warn('The organisation has no "'.HelpRequests::orderField().'" number field that the app can read. Nothing sent.');

            return self::SUCCESS;
        }

        try {
            $this->info('Updated the order on '.$github->pushOrders().' issue(s).');

            if ($this->option('dates')) {
                $sent = HelpRequest::query()
                    ->where('category', HelpRequests::orderedCategory())
                    ->where('status', HelpRequestStatus::InProgress)
                    ->whereNotNull('github_issue_number')
                    ->get()
                    ->filter(fn (HelpRequest $request): bool => $github->pushTargetDate($request))
                    ->count();

                $this->info("Sent {$sent} due date(s).");
            }
        } catch (ConnectionException|RequestException $exception) {
            // The next hourly run picks up where this one stopped.
            Log::warning('Could not send the order of the feature requests to GitHub', ['error' => $exception->getMessage()]);
            $this->warn('GitHub did not take it: '.$exception->getMessage());
        }

        return self::SUCCESS;
    }
}
