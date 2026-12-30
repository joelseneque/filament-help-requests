<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Joelseneque\HelpRequests\Enums\HelpRequestStatus;
use Joelseneque\HelpRequests\Filament\Resources\HelpRequests\Pages\ListHelpRequests;
use Joelseneque\HelpRequests\HelpRequests;
use Joelseneque\HelpRequests\Models\HelpRequest;
use Joelseneque\HelpRequests\Support\RequestOrder;
use Joelseneque\HelpRequests\Tests\Fixtures\User;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->feature = fn (array $attributes = [], ?int $issue = null): HelpRequest => HelpRequest::factory()
        ->when($issue !== null, fn ($factory) => $factory->linkedToIssue($issue))
        ->create(['category' => 'feature', ...$attributes]);

    // What GitHub holds, by issue number: ['Order' => 1, 'Target date' => '…'].
    $this->onGitHub = [];
    $this->writes = 0;

    $this->fakeGitHub = function (bool $hasOrderField = true): void {
        makeGitHubSettings();
        $names = [13 => 'Order', 12 => 'Target date'];

        Http::fake(function (Request $request) use ($hasOrderField, $names) {
            if (str_ends_with($request->url(), '/orgs/acme/issue-fields')) {
                return Http::response([...fakeIssueFields(), ...($hasOrderField ? [['id' => 13, 'name' => 'Order', 'data_type' => 'number']] : [])]);
            }

            preg_match('#/issues/(\d+)/issue-field-values(?:/(\d+))?$#', $request->url(), $matches);
            $this->writes++;

            if ($request->method() === 'DELETE') {
                unset($this->onGitHub[$matches[1]][$names[$matches[2]]]);

                return Http::response(null, 204);
            }

            foreach ($request['issue_field_values'] as $value) {
                $this->onGitHub[$matches[1]][$names[$value['field_id']]] = $value['value'];
            }

            return Http::response([]);
        });
    };
    $this->orders = fn (): array => array_filter(array_map(fn (array $fields): ?int => $fields['Order'] ?? null, $this->onGitHub));
});

it('puts a new feature request at the bottom, and leaves everything else out', function (): void {
    $first = ($this->feature)();
    HelpRequest::factory()->create(['category' => 'bug']);
    ($this->feature)(['is_internal' => true]);
    $second = ($this->feature)();

    expect(RequestOrder::places())->toBe([$first->id => 1, $second->id => 2]);
});

it('is dragged into order on the Features tab, and the issues follow', function (): void {
    ($this->fakeGitHub)();
    $this->actingAs(User::factory()->create());
    $one = ($this->feature)(issue: 31);
    $two = ($this->feature)(issue: 32);
    $three = ($this->feature)(issue: 33);
    $bug = HelpRequest::factory()->create(['category' => 'bug']);

    Livewire::test(ListHelpRequests::class)
        ->set('activeTab', 'features')
        ->call('toggleTableReordering')
        ->assertCanSeeTableRecords([$one, $two, $three], inOrder: true)
        ->assertCanNotSeeTableRecords([$bug])
        ->call('reorderTable', [(string) $three->id, (string) $one->id, (string) $two->id, (string) $bug->id, '999'])
        ->call('toggleTableReordering')
        ->assertCanSeeTableRecords([$three, $one, $two], inOrder: true);

    expect(($this->orders)())->toEqualCanonicalizing([33 => 1, 31 => 2, 32 => 3])
        ->and($this->onGitHub[33]['Order'])->toBe(1)
        ->and($bug->fresh()->feature_position)->toBeNull();
});

it('keeps one that is not on screen in its place, and mends ties', function (): void {
    [$one, $two, $three] = [($this->feature)(), ($this->feature)(), ($this->feature)()];
    HelpRequest::query()->update(['feature_position' => 1]);

    RequestOrder::reorder([$three->id, $one->id]);

    expect(array_keys(RequestOrder::places()))->toBe([$three->id, $two->id, $one->id])
        ->and(HelpRequest::query()->orderBy('feature_position')->pluck('feature_position')->all())->toBe([1, 2, 3]);
});

it('writes only the issues that differ', function (): void {
    ($this->fakeGitHub)();
    [$one, $two, $three] = [($this->feature)(issue: 31), ($this->feature)(issue: 32), ($this->feature)(issue: 33)];
    RequestOrder::reorder([$one->id, $two->id, $three->id]);
    $this->writes = 0;

    RequestOrder::reorder([$one->id, $three->id, $two->id]);

    expect($this->writes)->toBe(2)->and(($this->orders)())->toEqual([31 => 1, 32 => 3, 33 => 2]);
});

it('takes the order off one that is picked up, sends its due date, and moves the rest up', function (): void {
    ($this->fakeGitHub)();
    $one = ($this->feature)(issue: 31);
    $two = ($this->feature)(issue: 32);
    RequestOrder::reorder([$one->id, $two->id]);

    $one->update(['status' => HelpRequestStatus::InProgress, 'due_at' => '2027-02-01 17:00']);
    expect(($this->orders)())->toBe([32 => 1])->and($this->onGitHub[31]['Target date'])->toBe('2027-02-01');

    $one->update(['due_at' => '2027-02-08 17:00']);
    expect($this->onGitHub[31]['Target date'])->toBe('2027-02-08');

    $one->update(['status' => HelpRequestStatus::Open]);
    expect(($this->orders)())->toEqual([31 => 2, 32 => 1]);

    $two->delete();
    expect(($this->orders)())->toBe([31 => 1]);
});

it('gives an issue its place as soon as it is linked', function (): void {
    ($this->fakeGitHub)();
    $request = ($this->feature)();

    $request->update(['github_issue_number' => 40, 'github_repository' => 'acme/app']);

    expect(($this->orders)())->toBe([40 => 1])->and($request->fresh()->github_order)->toBe(1);
});

it('sends nothing until the organisation has the field, then catches up', function (): void {
    ($this->fakeGitHub)(hasOrderField: false);
    $request = ($this->feature)(issue: 31);
    RequestOrder::reorder([$request->id]);

    expect($this->writes)->toBe(0)->and($request->fresh()->github_order)->toBeNull();
    $this->artisan('help-requests:push-order')->expectsOutputToContain('no "Order" number field')->assertSuccessful();
});

it('catches up from the command, with the dates of what is being worked on', function (): void {
    ($this->fakeGitHub)();
    ($this->feature)(issue: 31);
    ($this->feature)(['status' => HelpRequestStatus::InProgress, 'due_at' => '2027-02-01 17:00'], 32);

    $this->artisan('help-requests:push-order --dates')->assertSuccessful();

    expect($this->onGitHub)->toBe([31 => ['Order' => 1], 32 => ['Target date' => '2027-02-01']]);
});

it('keeps trying an order GitHub did not take', function (): void {
    makeGitHubSettings();
    $this->down = true;
    Http::fake(fn (Request $request) => match (true) {
        str_ends_with($request->url(), '/issue-fields') => Http::response([['id' => 13, 'name' => 'Order', 'data_type' => 'number']]),
        default => Http::response([], $this->down ? 503 : 200),
    });
    $request = ($this->feature)(issue: 31);

    $this->artisan('help-requests:push-order')->assertSuccessful();
    expect($request->fresh()->github_order)->toBeNull();

    $this->down = false;
    $this->artisan('help-requests:push-order')->assertSuccessful();
    expect($request->fresh()->github_order)->toBe(1);
});

it('lets only the people the app names set the order', function (): void {
    HelpRequests::authorizeOrderingUsing(fn (User $user): bool => $user->email === 'boss@example.com');
    [$one, $two] = [($this->feature)(), ($this->feature)()];
    $drag = fn () => Livewire::test(ListHelpRequests::class)->set('activeTab', 'features')->call('reorderTable', [$two->id, $one->id]);

    $this->actingAs(User::factory()->create());
    $drag();
    expect(array_keys(RequestOrder::places()))->toBe([$one->id, $two->id]);

    $this->actingAs(User::factory()->create(['email' => 'boss@example.com']));
    $drag();
    expect(array_keys(RequestOrder::places()))->toBe([$two->id, $one->id]);
});

it('leaves out what the app says is not ready', function (): void {
    [$one, $two] = [($this->feature)(), ($this->feature)(['page_title' => 'Not approved'])];
    HelpRequests::narrowOrderUsing(fn ($query) => $query->where('page_title', '!=', 'Not approved'));

    expect(RequestOrder::places())->toBe([$one->id => 1]);
});

it('has no tabs or order when it is switched off', function (): void {
    config()->set('help-requests.ordering.enabled', false);
    $this->actingAs(User::factory()->create());
    $request = ($this->feature)();

    expect($request->feature_position)->toBeNull()->and(RequestOrder::places())->toBe([]);
    Livewire::test(ListHelpRequests::class)->assertCanSeeTableRecords([$request])->assertDontSee('Set order');
});

it('keeps the order an app already had when it is upgraded', function (bool $hadOwn, array $expected): void {
    $migration = include __DIR__.'/../../database/migrations/add_order_to_help_requests_table.php.stub';
    $migration->down();
    HelpRequest::withoutEvents(function () use ($hadOwn): void {
        ($this->feature)(['feature_position' => $hadOwn ? 2 : null]);
        ($this->feature)(['feature_position' => $hadOwn ? 1 : null]);
    });

    if (! $hadOwn) {
        Schema::table('help_requests', function ($table): void {
            $table->dropIndex(['feature_position']);
            $table->dropColumn('feature_position');
        });
    }

    $migration->up();

    expect(HelpRequest::query()->orderBy('id')->pluck('feature_position')->all())->toBe($expected);
})->with([[true, [2, 1]], [false, [1, 2]]]);
