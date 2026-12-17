<?php

namespace Joelseneque\HelpRequests\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Joelseneque\HelpRequests\Models\HelpRequest;
use Joelseneque\HelpRequests\Models\HelpRequestSetting;
use Joelseneque\HelpRequests\Services\GitHubIssueService;

/**
 * Safety net for the GitHub webhook — polls every linked issue so status changes
 * are still picked up if a webhook delivery is missed or was never configured.
 *
 * Every issue that fails to sync is logged, because a scheduled run's console output
 * goes nowhere. A temporary failure (GitHub unreachable or a 5xx) does not fail the
 * run: the next hourly run picks the issue up again.
 */
class SyncGitHubIssuesCommand extends Command
{
    protected $signature = 'help-requests:sync-github {--all : Also re-check requests already resolved or closed}';

    protected $description = 'Sync help request statuses with their linked GitHub issues';

    public function handle(GitHubIssueService $github): int
    {
        $settings = HelpRequestSetting::query()->first();

        if (! $settings?->isGithubConnected()) {
            $this->info('GitHub is not configured — nothing to sync.');

            return Command::SUCCESS;
        }

        $requests = HelpRequest::query()
            ->whereNotNull('github_issue_number')
            ->unless($this->option('all'), fn ($query) => $query->whereIn('status', ['open', 'in_progress']))
            ->get();

        if ($requests->isEmpty()) {
            $this->info('No linked help requests to sync.');

            return Command::SUCCESS;
        }

        $synced = 0;
        $failed = 0;
        $deferred = 0;

        foreach ($requests as $request) {
            $result = $github->syncFromGithub($request);

            if ($result['ok']) {
                $synced++;

                continue;
            }

            $transient = $result['transient'] ?? false;
            $transient ? $deferred++ : $failed++;

            Log::warning('Help request GitHub sync failed', [
                'help_request_id' => $request->id,
                'github_repository' => $request->github_repository,
                'github_issue_number' => $request->github_issue_number,
                'message' => $result['message'],
                'transient' => $transient,
            ]);

            $this->warn("Help request #{$request->id}: {$result['message']}");
        }

        $settings->update(['github_last_synced_at' => now()]);

        $this->info("Synced {$synced} help request(s)"
            .($failed > 0 ? ", {$failed} failed" : '')
            .($deferred > 0 ? ", {$deferred} skipped until the next run (GitHub unavailable)" : '')
            .'.');

        return $failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
