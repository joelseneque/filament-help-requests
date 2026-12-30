<?php

namespace Joelseneque\HelpRequests\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Joelseneque\HelpRequests\Enums\HelpRequestPriority;
use Joelseneque\HelpRequests\Enums\HelpRequestStatus;
use Joelseneque\HelpRequests\HelpRequests;
use Joelseneque\HelpRequests\Models\HelpRequest;
use Joelseneque\HelpRequests\Models\HelpRequestReply;
use Joelseneque\HelpRequests\Models\HelpRequestSetting;
use Joelseneque\HelpRequests\Support\RequestOrder;

/**
 * Mirrors help requests into GitHub issues and keeps the two in step.
 *
 * Which repository to use is chosen per database on the Help Request settings
 * page rather than in the environment, so every call reads the singleton
 * HelpRequestSetting.
 */
class GitHubIssueService
{
    public function __construct(protected GitHubAppTokenService $tokens) {}

    public function settings(): ?HelpRequestSetting
    {
        return HelpRequestSetting::query()->first();
    }

    public function isConfigured(): bool
    {
        return $this->tokens->isConfigured() && (bool) $this->settings()?->isGithubConnected();
    }

    /**
     * Every repository the installation can reach, for the settings page picker.
     *
     * Cached briefly because a Filament Select re-evaluates its options on every
     * render, and the list only changes when the installation is reconfigured.
     *
     * @return array<string, string> Full name keyed to itself, for a Select.
     */
    public function availableRepositories(bool $fresh = false): array
    {
        $settings = $this->settings();

        if (! $settings?->isGithubInstalled()) {
            return [];
        }

        $cacheKey = "github-repositories-{$settings->github_installation_id}";

        if (! $fresh && ($cached = Cache::get($cacheKey))) {
            return $cached;
        }

        $repositories = $this->fetchRepositories($settings);

        // Never cache an empty list — a transient API failure would otherwise
        // leave the picker blank for the whole cache window.
        if ($repositories !== []) {
            Cache::put($cacheKey, $repositories, now()->addMinutes(5));
        }

        return $repositories;
    }

    /**
     * @return array<string, string>
     */
    protected function fetchRepositories(HelpRequestSetting $settings): array
    {
        $repositories = [];
        $page = 1;

        do {
            try {
                $response = $this->client($settings)
                    ->get('/installation/repositories', ['per_page' => 100, 'page' => $page]);
            } catch (\Throwable $e) {
                Log::error('Could not list GitHub repositories', ['error' => $e->getMessage()]);

                return $repositories;
            }

            if ($response->failed()) {
                Log::error('GitHub repository listing rejected', [
                    'status' => $response->status(),
                    'body' => $response->json(),
                ]);

                return $repositories;
            }

            foreach ($response->json('repositories', []) as $repository) {
                $repositories[$repository['full_name']] = $repository['full_name'];
            }

            $page++;
            // GitHub caps a page at 100; a short page means we have them all.
        } while (count($response->json('repositories', [])) === 100);

        ksort($repositories);

        return $repositories;
    }

    /**
     * Verify the installation can actually write issues to the chosen repository.
     *
     * @return array{ok: bool, message: string}
     */
    public function testConnection(): array
    {
        if (! $this->tokens->isConfigured()) {
            return ['ok' => false, 'message' => 'The GitHub App is not configured. Set GITHUB_APP_ID and GITHUB_APP_PRIVATE_KEY in the environment.'];
        }

        $settings = $this->settings();

        if (! $settings?->isGithubInstalled()) {
            return ['ok' => false, 'message' => 'The GitHub App is not installed yet. Use Connect to GitHub to install it.'];
        }

        if (blank($settings->github_repository)) {
            return ['ok' => false, 'message' => 'Connected to GitHub, but no repository has been selected yet.'];
        }

        $repository = $settings->githubRepository();

        try {
            $response = $this->client($settings)->get("/repos/{$repository}");
        } catch (\Throwable $e) {
            Log::error('GitHub connection test failed', ['error' => $e->getMessage()]);

            return ['ok' => false, 'message' => 'Could not reach GitHub: '.$e->getMessage()];
        }

        if ($response->status() === 401) {
            return ['ok' => false, 'message' => 'GitHub rejected the installation token (401). Reconnect the app.'];
        }

        if ($response->status() === 404) {
            return ['ok' => false, 'message' => "Repository {$repository} was not found, or the installation has no access to it. Check the repository is included in the app installation."];
        }

        if ($response->failed()) {
            return ['ok' => false, 'message' => "GitHub returned {$response->status()}: ".$this->errorMessage($response->json())];
        }

        if ($response->json('has_issues') === false) {
            return ['ok' => false, 'message' => "Issues are disabled on {$repository}. Enable them in the repository settings."];
        }

        // The repository `permissions` block reflects contents access, which this
        // app does not request — the granted issues permission is the one that
        // decides whether an issue can be created.
        $installation = $this->tokens->fetchInstallation((int) $settings->github_installation_id);

        if (($installation['permissions']['issues'] ?? null) !== 'write') {
            return ['ok' => false, 'message' => "Connected to {$repository}, but the app installation does not have write access to Issues."];
        }

        // Not a failure: issues are still created without the fields, but this
        // is where an admin finds out the permission or the fields are missing.
        $fieldNames = collect($this->issueFields($repository, fresh: true))
            ->map(fn (array $field): string => Str::lower((string) ($field['name'] ?? '')));
        $fields = $fieldNames->contains('priority') && $fieldNames->contains('target date')
            ? ' Priority and Target date fields: found.'
            : ' Priority and Target date fields: not available. Give the app read access to the organisation\'s issue fields, or ignore this for a repository owned by a personal account.';

        if (HelpRequests::orderedCategory() !== null) {
            $name = HelpRequests::orderField();
            $fields .= $this->orderField($repository) !== null
                ? " {$name} field: found."
                : " {$name} field: not available. Add a number field called {$name} to the organisation's issue fields to see the order of feature requests on their issues.";
        }

        return ['ok' => true, 'message' => 'Connected to '.$response->json('full_name', $repository).'.'.$fields];
    }

    /**
     * Create the GitHub issue mirroring a help request.
     *
     * @return array{ok: bool, message: string}
     */
    public function createIssue(HelpRequest $helpRequest): array
    {
        $settings = $this->settings();

        if (! $settings?->isGithubConnected()) {
            return ['ok' => false, 'message' => 'GitHub is not configured.'];
        }

        if ($helpRequest->hasGithubIssue()) {
            return ['ok' => false, 'message' => "This request is already linked to issue #{$helpRequest->github_issue_number}."];
        }

        $repository = $settings->githubRepository();
        $defaults = $settings->github_default_labels ?? [];

        $labels = HelpRequests::issueLabels($helpRequest, $defaults);
        $fieldValues = $this->issueFieldValues($helpRequest, $repository);

        $payload = array_filter([
            'title' => $this->issueTitle($helpRequest),
            'body' => $this->issueBody($helpRequest),
            'labels' => $labels ?: null,
            'issue_field_values' => $fieldValues ?: null,
        ]);

        try {
            $response = $this->client($settings)->post("/repos/{$repository}/issues", $payload);

            // A label the app's hook added may not exist on the repository, or
            // a field value may no longer fit the field. Losing those is better
            // than losing the issue, so try once more with only the saved
            // default labels and no field values.
            if ($response->status() === 422 && ($labels !== $defaults || $fieldValues !== [])) {
                Log::warning('GitHub rejected the issue labels or fields, retrying with the default labels', [
                    'help_request_id' => $helpRequest->id,
                    'labels' => $labels,
                    'issue_field_values' => $fieldValues,
                    'body' => $response->json(),
                ]);

                $response = $this->client($settings)->post(
                    "/repos/{$repository}/issues",
                    array_filter([...$payload, 'labels' => $defaults ?: null, 'issue_field_values' => null]),
                );
            }
        } catch (\Throwable $e) {
            Log::error('GitHub issue creation failed', [
                'help_request_id' => $helpRequest->id,
                'error' => $e->getMessage(),
            ]);

            return ['ok' => false, 'message' => 'Could not reach GitHub: '.$e->getMessage()];
        }

        if ($response->failed()) {
            Log::error('GitHub issue creation rejected', [
                'help_request_id' => $helpRequest->id,
                'status' => $response->status(),
                'body' => $response->json(),
            ]);

            return ['ok' => false, 'message' => "GitHub returned {$response->status()}: ".$this->errorMessage($response->json())];
        }

        $issue = $response->json();

        $helpRequest->update([
            'github_issue_number' => $issue['number'] ?? null,
            'github_repository' => $repository,
            'github_issue_url' => $issue['html_url'] ?? null,
            'github_issue_state' => $issue['state'] ?? 'open',
            'github_synced_at' => now(),
        ]);

        return ['ok' => true, 'message' => "Created issue #{$helpRequest->github_issue_number} in {$repository}."];
    }

    /**
     * Pull the current issue state from GitHub and apply it locally.
     *
     * `transient` is true when GitHub could not be reached or answered with a server
     * error: worth trying again later, not a sign that anything is misconfigured.
     *
     * @return array{ok: bool, message: string, transient?: bool}
     */
    public function syncFromGithub(HelpRequest $helpRequest): array
    {
        $settings = $this->settings();

        if (! $settings?->isGithubConnected()) {
            return ['ok' => false, 'message' => 'GitHub is not configured.'];
        }

        if (! $helpRequest->hasGithubIssue()) {
            return ['ok' => false, 'message' => 'This request is not linked to a GitHub issue.'];
        }

        $repository = $helpRequest->github_repository ?: $settings->githubRepository();

        try {
            $response = $this->client($settings)->get("/repos/{$repository}/issues/{$helpRequest->github_issue_number}");
        } catch (\Throwable $e) {
            Log::error('GitHub issue fetch failed', [
                'help_request_id' => $helpRequest->id,
                'error' => $e->getMessage(),
            ]);

            return ['ok' => false, 'message' => 'Could not reach GitHub: '.$e->getMessage(), 'transient' => true];
        }

        if ($response->status() === 404) {
            return ['ok' => false, 'message' => "Issue #{$helpRequest->github_issue_number} no longer exists in {$repository}."];
        }

        if ($response->failed()) {
            return [
                'ok' => false,
                'message' => "GitHub returned {$response->status()}: ".$this->errorMessage($response->json()),
                'transient' => $response->serverError(),
            ];
        }

        $status = $this->applyIssue($helpRequest, $response->json());

        return ['ok' => true, 'message' => "Issue #{$helpRequest->github_issue_number} is {$helpRequest->github_issue_state} — status set to {$status->getLabel()}."];
    }

    /**
     * Apply a GitHub issue payload (from the API or a webhook) to a help request.
     */
    public function applyIssue(HelpRequest $helpRequest, array $issue): HelpRequestStatus
    {
        $status = $this->statusForIssue($issue, $helpRequest->status);

        $helpRequest->update([
            'status' => $status,
            'resolved_at' => $status === HelpRequestStatus::Resolved ? ($helpRequest->resolved_at ?? now()) : null,
            'github_issue_url' => $issue['html_url'] ?? $helpRequest->github_issue_url,
            'github_issue_state' => $issue['state'] ?? $helpRequest->github_issue_state,
            'github_synced_at' => now(),
        ]);

        return $status;
    }

    /**
     * Push a local status change back to the linked issue, closing or reopening
     * it so both systems agree.
     *
     * @return array{ok: bool, message: string}
     */
    public function pushStatus(HelpRequest $helpRequest): array
    {
        $settings = $this->settings();

        if (! $settings?->isGithubConnected() || ! $helpRequest->hasGithubIssue()) {
            return ['ok' => false, 'message' => 'Nothing to push.'];
        }

        $repository = $helpRequest->github_repository ?: $settings->githubRepository();

        $payload = match ($helpRequest->status) {
            HelpRequestStatus::Resolved => ['state' => 'closed', 'state_reason' => 'completed'],
            HelpRequestStatus::Closed => ['state' => 'closed', 'state_reason' => 'not_planned'],
            default => ['state' => 'open', 'state_reason' => 'reopened'],
        };

        if (($helpRequest->github_issue_state ?? 'open') === $payload['state']) {
            return ['ok' => true, 'message' => 'GitHub is already up to date.'];
        }

        try {
            $response = $this->client($settings)
                ->patch("/repos/{$repository}/issues/{$helpRequest->github_issue_number}", $payload);
        } catch (\Throwable $e) {
            Log::error('GitHub issue update failed', [
                'help_request_id' => $helpRequest->id,
                'error' => $e->getMessage(),
            ]);

            return ['ok' => false, 'message' => 'Could not reach GitHub: '.$e->getMessage()];
        }

        if ($response->failed()) {
            Log::error('GitHub issue update rejected', [
                'help_request_id' => $helpRequest->id,
                'status' => $response->status(),
                'body' => $response->json(),
            ]);

            return ['ok' => false, 'message' => "GitHub returned {$response->status()}: ".$this->errorMessage($response->json())];
        }

        $helpRequest->update([
            'github_issue_state' => $response->json('state', $payload['state']),
            'github_synced_at' => now(),
        ]);

        return ['ok' => true, 'message' => "Issue #{$helpRequest->github_issue_number} set to {$helpRequest->github_issue_state}."];
    }

    /**
     * Values for GitHub's default Priority and Target date issue fields.
     *
     * Empty when the request has no due date (nobody chose its priority) or
     * the organisation's fields can't be read: a personal-account repository,
     * an app without the issue fields permission, or a renamed field. The
     * issue body still shows the priority, so nothing is lost but the field.
     *
     * @return list<array{field_id: int, value: string}>
     */
    public function issueFieldValues(HelpRequest $helpRequest, string $repository): array
    {
        if ($helpRequest->due_at === null) {
            return [];
        }

        $fields = collect($this->issueFields($repository))
            ->keyBy(fn (array $field): string => Str::lower((string) ($field['name'] ?? '')));

        $values = [];
        $priority = $fields->get('priority');
        $option = $helpRequest->priority->getLabel();

        // A single-select value must name an existing option.
        if (($priority['data_type'] ?? null) === 'single_select' && collect($priority['options'] ?? [])->contains('name', $option)) {
            $values[] = ['field_id' => (int) $priority['id'], 'value' => $option];
        }

        $target = $fields->get('target date');

        if (($target['data_type'] ?? null) === 'date') {
            $values[] = ['field_id' => (int) $target['id'], 'value' => $helpRequest->due_at->toDateString()];
        }

        return $values;
    }

    /**
     * The issue fields of the organisation that owns $repository.
     *
     * Cached for an hour, since every new issue needs them and they rarely
     * change. A failed lookup is never cached, so granting the permission
     * takes effect on the next issue.
     *
     * @return list<array<string, mixed>>
     */
    public function issueFields(string $repository, bool $fresh = false): array
    {
        $settings = $this->settings();
        $owner = Str::before($repository, '/');

        if (! $settings?->isGithubConnected() || $owner === '') {
            return [];
        }

        $cacheKey = "github-issue-fields-{$owner}";

        if (! $fresh && ($cached = Cache::get($cacheKey))) {
            return $cached;
        }

        try {
            $response = $this->client($settings)->get("/orgs/{$owner}/issue-fields");
        } catch (\Throwable $e) {
            Log::warning('Could not look up the GitHub issue fields', ['owner' => $owner, 'error' => $e->getMessage()]);

            return [];
        }

        // 404 is the normal answer for a personal-account repository, which
        // has no issue fields; anything else is worth a warning.
        if ($response->status() === 404) {
            return [];
        }

        if ($response->failed() || ! is_array($response->json()) || ! array_is_list($response->json())) {
            Log::warning('GitHub issue fields are not available', [
                'owner' => $owner,
                'status' => $response->status(),
                'body' => $response->json(),
            ]);

            return [];
        }

        $fields = array_values(array_filter($response->json(), 'is_array'));

        if ($fields !== []) {
            Cache::put($cacheKey, $fields, now()->addHour());
        }

        return $fields;
    }

    /**
     * Tell the linked issue an admin re-triaged the request: a comment, and
     * the Priority and Target date fields updated. The body is left alone so
     * edits made on GitHub survive. The field update is best-effort, since
     * the comment already carries the news.
     *
     * @return array{ok: bool, message: string}
     */
    public function pushPriority(HelpRequest $helpRequest, HelpRequestPriority $previous): array
    {
        $settings = $this->settings();

        if (! $settings?->isGithubConnected() || ! $helpRequest->hasGithubIssue()) {
            return ['ok' => false, 'message' => 'Nothing to push.'];
        }

        if ($previous === $helpRequest->priority || $helpRequest->due_at === null) {
            return ['ok' => true, 'message' => 'GitHub is already up to date.'];
        }

        $repository = $helpRequest->github_repository ?: $settings->githubRepository();
        $issue = "/repos/{$repository}/issues/{$helpRequest->github_issue_number}";
        $body = "Priority changed from {$previous->getLabel()} to {$helpRequest->priority->getLabel()} in "
            .HelpRequests::appName().' · due '.$helpRequest->due_at->format('d M Y, g:i A');

        try {
            $response = $this->client($settings)->post("{$issue}/comments", ['body' => $body]);

            $fieldValues = $response->successful() ? $this->issueFieldValues($helpRequest, $repository) : [];

            if ($fieldValues !== []) {
                // Its own try: the comment is already posted, so a failure here
                // must not report the re-triage as failed (a retry would post
                // the comment twice).
                try {
                    $fields = $this->client($settings)->post("{$issue}/issue-field-values", ['issue_field_values' => $fieldValues]);
                    $fieldError = $fields->failed() ? ['status' => $fields->status(), 'body' => $fields->json()] : null;
                } catch (\Throwable $e) {
                    $fieldError = ['error' => $e->getMessage()];
                }

                if ($fieldError !== null) {
                    Log::warning('GitHub issue field update failed', ['help_request_id' => $helpRequest->id, ...$fieldError]);
                }
            }
        } catch (\Throwable $e) {
            Log::error('GitHub priority update failed', [
                'help_request_id' => $helpRequest->id,
                'error' => $e->getMessage(),
            ]);

            return ['ok' => false, 'message' => 'Could not reach GitHub: '.$e->getMessage()];
        }

        if ($response->failed()) {
            Log::error('GitHub priority comment rejected', [
                'help_request_id' => $helpRequest->id,
                'status' => $response->status(),
                'body' => $response->json(),
            ]);

            return ['ok' => false, 'message' => "GitHub returned {$response->status()}: ".$this->errorMessage($response->json())];
        }

        $helpRequest->update(['github_synced_at' => now()]);

        return ['ok' => true, 'message' => "Issue #{$helpRequest->github_issue_number} told about the new priority."];
    }

    /**
     * The organisation's number field that holds a feature request's place.
     *
     * @return array<string, mixed>|null
     */
    public function orderField(string $repository, bool $fresh = false): ?array
    {
        return collect($this->issueFields($repository, $fresh))->first(
            fn (array $field): bool => ($field['data_type'] ?? null) === 'number'
                && strcasecmp((string) ($field['name'] ?? ''), HelpRequests::orderField()) === 0,
        );
    }

    /**
     * Put every feature request's place on its issue, writing only the ones
     * that differ from what GitHub was last told. One that left the queue has
     * its Order taken off and, while it is being worked on, its due date sent.
     *
     * @return int How many issues changed.
     *
     * @throws ConnectionException|RequestException When GitHub is unreachable
     *                                              or asks to slow down, so the job tries again.
     */
    public function pushOrders(): int
    {
        if (HelpRequests::orderedCategory() === null) {
            return 0;
        }

        $places = RequestOrder::places();
        $changed = 0;

        $requests = HelpRequest::query()
            ->whereNotNull('github_issue_number')
            ->where(fn (Builder $query): Builder => $query->whereKey(array_keys($places))->orWhereNotNull('github_order'))
            ->get()
            ->sortBy(fn (HelpRequest $request): int => $places[$request->id] ?? 0);

        foreach ($requests as $request) {
            $place = $places[$request->id] ?? null;

            if ($request->github_order === $place) {
                continue;
            }

            $repository = $request->github_repository ?: $this->settings()->githubRepository();

            $sent = $place === null
                ? $this->clearOrder($repository, $request->github_issue_number)
                : $this->writeField($repository, $request->github_issue_number, $this->orderField($repository), $place);

            if (! $sent) {
                continue;
            }

            // Not through the model: GitHub being told is not a change to the request.
            HelpRequest::query()->whereKey($request->id)->toBase()->update(['github_order' => $place]);
            $changed++;

            if ($place === null && $request->status === HelpRequestStatus::InProgress) {
                $this->pushTargetDate($request);
            }
        }

        return $changed;
    }

    /**
     * Take the Order off an issue.
     */
    public function clearOrder(string $repository, int $number): bool
    {
        return $this->writeField($repository, $number, $this->orderField($repository), null);
    }

    /**
     * Send a request's due date to its issue's Target date.
     */
    public function pushTargetDate(HelpRequest $helpRequest): bool
    {
        if (! $helpRequest->hasGithubIssue()) {
            return false;
        }

        $repository = $helpRequest->github_repository ?: $this->settings()->githubRepository();
        $field = collect($this->issueFields($repository))->first(
            fn (array $field): bool => ($field['data_type'] ?? null) === 'date'
                && strcasecmp((string) ($field['name'] ?? ''), 'Target date') === 0,
        );

        return $this->writeField($repository, $helpRequest->github_issue_number, $field, $helpRequest->due_at?->toDateString());
    }

    /**
     * Set one issue field, or clear it with null, leaving the others alone.
     *
     * @param  array<string, mixed>|null  $field
     */
    protected function writeField(string $repository, int $number, ?array $field, int|string|null $value): bool
    {
        if ($field === null) {
            return false;
        }

        $url = "/repos/{$repository}/issues/{$number}/issue-field-values";
        $client = $this->client($this->settings());

        $response = $value === null
            ? $client->delete("{$url}/{$field['id']}")
            : $client->post($url, ['issue_field_values' => [['field_id' => (int) $field['id'], 'value' => $value]]]);

        // Nothing was set, or the issue has gone: cleared either way.
        if ($response->successful() || ($value === null && $response->status() === 404)) {
            return true;
        }

        if ($response->serverError() || in_array($response->status(), [401, 403, 429], true)) {
            $response->throw();
        }

        Log::warning('GitHub refused an issue field', [
            'repository' => $repository,
            'issue' => $number,
            'field' => $field['name'] ?? null,
            'status' => $response->status(),
            'body' => $response->json(),
        ]);

        return false;
    }

    /**
     * Mirror a reply written in the app onto the linked issue, so the dev team
     * sees on the issue what the requester was told.
     *
     * This is one-way: comments made on the issue are the team's own internal
     * discussion and are never pulled back into the help request thread.
     *
     * @return array{ok: bool, message: string}
     */
    public function postComment(HelpRequestReply $reply): array
    {
        $settings = $this->settings();
        $helpRequest = $reply->helpRequest;

        if (! $settings?->isGithubConnected() || ! $helpRequest?->hasGithubIssue()) {
            return ['ok' => false, 'message' => 'Nothing to post.'];
        }

        if ($reply->isPostedToGithub()) {
            return ['ok' => false, 'message' => 'This reply is already on the GitHub issue.'];
        }

        $repository = $helpRequest->github_repository ?: $settings->githubRepository();
        $appName = HelpRequests::appName();
        $author = $reply->user ? HelpRequests::userName($reply->user) : $appName;

        $body = "**{$author}** replied in {$appName}:\n\n{$reply->body}";

        foreach ($this->attachmentMarkdown($reply) as $line) {
            $body .= "\n\n{$line}";
        }

        try {
            $response = $this->client($settings)->post(
                "/repos/{$repository}/issues/{$helpRequest->github_issue_number}/comments",
                ['body' => $body],
            );
        } catch (\Throwable $e) {
            Log::error('GitHub comment failed', [
                'help_request_reply_id' => $reply->id,
                'error' => $e->getMessage(),
            ]);

            return ['ok' => false, 'message' => 'Could not reach GitHub: '.$e->getMessage()];
        }

        if ($response->failed()) {
            Log::error('GitHub comment rejected', [
                'help_request_reply_id' => $reply->id,
                'status' => $response->status(),
                'body' => $response->json(),
            ]);

            return ['ok' => false, 'message' => "GitHub returned {$response->status()}: ".$this->errorMessage($response->json())];
        }

        $reply->update(['github_comment_id' => $response->json('id')]);

        return ['ok' => true, 'message' => 'Comment posted to GitHub.'];
    }

    /**
     * Map a GitHub issue to a help request status.
     *
     * An open issue keeps an existing "In Progress" status rather than dropping
     * it back to "Open" — GitHub has no equivalent state, so the local value is
     * the more specific one.
     */
    public function statusForIssue(array $issue, ?HelpRequestStatus $current = null): HelpRequestStatus
    {
        if (($issue['state'] ?? 'open') !== 'closed') {
            return $current === HelpRequestStatus::InProgress
                ? HelpRequestStatus::InProgress
                : HelpRequestStatus::Open;
        }

        return ($issue['state_reason'] ?? null) === 'not_planned'
            ? HelpRequestStatus::Closed
            : HelpRequestStatus::Resolved;
    }

    protected function client(HelpRequestSetting $settings): PendingRequest
    {
        return Http::withToken($this->tokens->installationToken($settings))
            ->baseUrl(rtrim((string) config('help-requests.github.api_url'), '/'))
            ->withHeaders([
                'Accept' => 'application/vnd.github+json',
                'X-GitHub-Api-Version' => '2022-11-28',
            ])
            ->timeout(20);
    }

    protected function issueTitle(HelpRequest $helpRequest): string
    {
        $summary = Str::of($helpRequest->comment)->squish()->limit(80)->toString();

        $category = $helpRequest->categoryLabel();

        return "Help request #{$helpRequest->id}".($category ? " [{$category}]" : '').": {$summary}";
    }

    protected function issueBody(HelpRequest $helpRequest): string
    {
        $helpRequest->loadMissing('user');

        $lines = [
            '**Submitted by:** '.HelpRequests::userName($helpRequest->user).($helpRequest->user?->email ? " ({$helpRequest->user->email})" : ''),
            '**Submitted at:** '.$helpRequest->created_at?->format('d M Y, g:i A'),
        ];

        if ($category = $helpRequest->categoryLabel()) {
            $lines[] = "**Type:** {$category}";
        }

        if ($helpRequest->due_at) {
            $lines[] = "**Priority:** {$helpRequest->priority->getLabel()} · due {$helpRequest->due_at->format('d M Y, g:i A')}";
        }

        if ($helpRequest->page_title || $helpRequest->page_url) {
            $lines[] = '**Page:** '.($helpRequest->page_url
                ? '['.($helpRequest->page_title ?: $helpRequest->page_url).']('.$helpRequest->page_url.')'
                : $helpRequest->page_title);
        }

        $lines[] = '';
        $lines[] = '---';
        $lines[] = '';
        $lines[] = $helpRequest->comment;

        if ($helpRequest->hasVideo()) {
            $lines[] = '';
            $lines[] = '**Video:** '.$helpRequest->video_url;
        }

        foreach ($this->attachmentMarkdown($helpRequest) as $line) {
            $lines[] = '';
            $lines[] = $line;
        }

        $lines[] = '';
        $lines[] = '---';
        $lines[] = '';
        $lines[] = '[View in '.HelpRequests::appName().']('.HelpRequests::adminUrl($helpRequest).')';
        $lines[] = '';
        $lines[] = '<sub>Closing this issue marks the help request as resolved. Closing it as "not planned" marks it closed.</sub>';

        return implode("\n", $lines);
    }

    protected function errorMessage(mixed $body): string
    {
        if (is_array($body) && isset($body['message'])) {
            return (string) $body['message'];
        }

        return 'Unknown error.';
    }

    /**
     * Images embed in the issue; other files become links. Brackets are
     * stripped from names so they cannot break out of the markdown link text.
     *
     * @return list<string>
     */
    protected function attachmentMarkdown(HelpRequest|HelpRequestReply $record): array
    {
        return array_map(function (string $path) use ($record): string {
            $name = str_replace(['[', ']'], '', $record->attachmentName($path));
            $link = "[{$name}](<{$record->attachmentUrl($path)}>)";

            return $record->isImageAttachment($path) ? "!{$link}" : $link;
        }, $record->attachmentPaths());
    }
}
