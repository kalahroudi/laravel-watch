<?php

use Kalahroudi\Watch\Ai\Agents\TriageAgent;
use Kalahroudi\Watch\Livewire\IssueShow;
use Kalahroudi\Watch\Livewire\Issues;
use Kalahroudi\Watch\Storage\Models\Issue;
use Kalahroudi\Watch\Storage\Models\IssueComment;
use Kalahroudi\Watch\Tests\Support\DashboardFixture;
use Livewire\Livewire;

beforeEach(function () {
    app()['env'] = 'local';
});

afterEach(function () {
    app()['env'] = 'testing';
});

describe('Issues list', function () {
    beforeEach(function () {
        makeIssue(['title' => 'Open exception alpha', 'type' => 'exception', 'status' => 'open', 'last_seen_at' => nowMs() - 1000]);
        makeIssue(['title' => 'Open slow route beta', 'type' => 'performance', 'status' => 'open', 'last_seen_at' => nowMs() - 2000]);
        makeIssue(['title' => 'Open failing job gamma', 'type' => 'job', 'status' => 'open', 'assignee' => 'Marzieh', 'last_seen_at' => nowMs() - 3000]);
        makeIssue(['title' => 'Resolved query delta', 'type' => 'query', 'status' => 'resolved', 'last_seen_at' => nowMs() - 4000]);
        makeIssue(['title' => 'Ignored exception epsilon', 'type' => 'exception', 'status' => 'ignored', 'last_seen_at' => nowMs() - 5000]);
    });

    it('lists open issues by default, newest activity first', function () {
        Livewire::test(Issues::class)
            ->assertSet('status', 'open')
            ->assertSeeInOrder(['Open exception alpha', 'Open slow route beta', 'Open failing job gamma'])
            ->assertDontSee('Resolved query delta')
            ->assertDontSee('Ignored exception epsilon');
    });

    it('filters by status', function (string $status, array $visible, array $hidden) {
        $component = Livewire::test(Issues::class)->set('status', $status);

        foreach ($visible as $title) {
            $component->assertSee($title);
        }

        foreach ($hidden as $title) {
            $component->assertDontSee($title);
        }
    })->with([
        'resolved' => ['resolved', ['Resolved query delta'], ['Open exception alpha', 'Ignored exception epsilon']],
        'ignored' => ['ignored', ['Ignored exception epsilon'], ['Open exception alpha', 'Resolved query delta']],
        'all' => ['all', ['Open exception alpha', 'Resolved query delta', 'Ignored exception epsilon'], []],
    ]);

    it('filters by type', function (string $type, string $visible) {
        $component = Livewire::test(Issues::class)->set('status', 'all')->set('type', $type);

        expect($component->instance()->issues()->pluck('title')->all())->toContain($visible);

        $component->assertSee($visible);
    })->with([
        ['exception', 'Open exception alpha'],
        ['performance', 'Open slow route beta'],
        ['job', 'Open failing job gamma'],
        ['query', 'Resolved query delta'],
    ]);

    it('only keeps issues of the chosen type', function () {
        $titles = Livewire::test(Issues::class)->set('status', 'all')->set('type', 'exception')->instance()->issues()->pluck('title')->sort()->values()->all();

        expect($titles)->toBe(['Ignored exception epsilon', 'Open exception alpha']);
    });

    it('combines the status and type filters', function () {
        Livewire::test(Issues::class)
            ->set('status', 'ignored')
            ->set('type', 'job')
            ->assertSee('No issues match these filters.');
    });

    it('searches the title', function () {
        Livewire::test(Issues::class)
            ->set('status', 'all')
            ->set('search', 'beta')
            ->assertSee('Open slow route beta')
            ->assertDontSee('Open exception alpha')
            ->assertDontSee('Resolved query delta');
    });

    it('searches the assignee', function () {
        Livewire::test(Issues::class)
            ->set('search', 'Marzieh')
            ->assertSee('Open failing job gamma')
            ->assertDontSee('Open exception alpha');
    });

    it('treats search as a substring, case-insensitively', function () {
        Livewire::test(Issues::class)->set('status', 'all')->set('search', 'ROUTE')->assertSee('Open slow route beta');
    });

    it('shows the filtered empty state when nothing matches', function () {
        Livewire::test(Issues::class)
            ->set('search', 'no such thing')
            ->assertSee('No issues match these filters.')
            ->assertDontSee('No issues recorded yet.');
    });

    it('shows the display number, type, event and user counts for every issue', function () {
        Livewire::test(Issues::class)
            ->assertSee('WATCH-')
            ->assertSee('EXCEPTION')
            ->assertSee('PERFORMANCE')
            ->assertSee('JOB')
            ->assertSee('1 events')
            ->assertSee('Unassigned')
            ->assertSee('Marzieh');
    });

    it('selects the first issue automatically and shows its detail', function () {
        $first = Issue::query()->where('title', 'Open exception alpha')->first();

        Livewire::test(Issues::class)
            ->assertSet('selected', $first->id)
            ->assertSeeLivewire(IssueShow::class);
    });

    it('switches the detail panel when an issue is selected ', function () {
        $other = Issue::query()->where('title', 'Open failing job gamma')->first();

        Livewire::test(Issues::class)
            ->call('select', $other->id)
            ->assertSet('selected', $other->id)
            ->assertSee('Open failing job gamma');
    });

    it('limits the list to 50 issues', function () {
        foreach (range(1, 55) as $i) {
            makeIssue(['title' => 'Bulk '.$i]);
        }

        expect(Livewire::test(Issues::class)->set('status', 'all')->instance()->issues())->toHaveCount(50);
    });

    it('reads the status from the url', function () {
        $component = Livewire::withQueryParams(['status' => 'resolved'])->test(Issues::class);

        expect($component->get('status'))->toBe('resolved');
        $component->assertSee('Resolved query delta')->assertDontSee('Open exception alpha');
    });

    it('shows the empty state when no issue exists at all', function () {
        Issue::query()->delete();

        Livewire::test(Issues::class)->assertSee('No issues recorded yet.');
    });
});

describe('IssueShow', function () {
    beforeEach(function () {
        $this->issue = makeIssue(['title' => 'Checkout is broken', 'status' => 'open', 'priority' => 'medium', 'assignee' => null]);
    });

    it('renders the issue', function () {
        Livewire::test(IssueShow::class, ['number' => $this->issue->number])
            ->assertSet('assignee', '')
            ->assertSet('priority', 'medium')
            ->assertSee('Checkout is broken')
            ->assertSee($this->issue->displayNumber())
            ->assertSee('Resolve')
            ->assertSee('Ignore')
            ->assertDontSee('Reopen');
    });

    it('prefills the assignee and priority from the issue', function () {
        $issue = makeIssue(['assignee' => 'Sara', 'priority' => 'high']);

        Livewire::test(IssueShow::class, ['number' => $issue->number])
            ->assertSet('assignee', 'Sara')
            ->assertSet('priority', 'high');
    });

    it('assigns the issue', function () {
        Livewire::test(IssueShow::class, ['number' => $this->issue->number])
            ->set('assignee', '  Sara  ')
            ->call('saveAssignee');

        expect($this->issue->fresh()->assignee)->toBe('Sara');
    });

    it('unassigns the issue when the assignee is cleared', function () {
        $this->issue->update(['assignee' => 'Sara']);

        Livewire::test(IssueShow::class, ['number' => $this->issue->number])
            ->set('assignee', '   ')
            ->call('saveAssignee');

        expect($this->issue->fresh()->assignee)->toBeNull();
    });

    it('changes the priority', function (string $priority) {
        Livewire::test(IssueShow::class, ['number' => $this->issue->number])
            ->set('priority', $priority)
            ->call('savePriority');

        expect($this->issue->fresh()->priority)->toBe($priority);
    })->with(['low', 'medium', 'high']);

    it('rejects an unknown priority', function () {
        Livewire::test(IssueShow::class, ['number' => $this->issue->number])
            ->set('priority', 'urgent')
            ->call('savePriority');

        expect($this->issue->fresh()->priority)->toBe('medium');
    });

    it('resolves the issue and offers to reopen it', function () {
        Livewire::test(IssueShow::class, ['number' => $this->issue->number])
            ->call('resolve')
            ->assertSee('Reopen')
            ->assertSee('Resolved')
            ->assertDontSee('wire:click="resolve"', false);

        $fresh = $this->issue->fresh();

        expect($fresh->status)->toBe('resolved')->and($fresh->resolved_at)->not->toBeNull();
    });

    it('ignores the issue', function () {
        Livewire::test(IssueShow::class, ['number' => $this->issue->number])
            ->call('ignore')
            ->assertSee('Reopen')
            ->assertSee('Ignored');

        expect($this->issue->fresh()->status)->toBe('ignored');
    });

    it('reopens a resolved issue and clears resolved_at', function () {
        $this->issue->update(['status' => 'resolved', 'resolved_at' => now()]);

        Livewire::test(IssueShow::class, ['number' => $this->issue->number])
            ->call('reopen')
            ->assertSee('Resolve')
            ->assertDontSee('Reopen');

        $fresh = $this->issue->fresh();

        expect($fresh->status)->toBe('open')->and($fresh->resolved_at)->toBeNull();
    });

    it('reopens an ignored issue', function () {
        $this->issue->update(['status' => 'ignored']);

        Livewire::test(IssueShow::class, ['number' => $this->issue->number])->call('reopen');

        expect($this->issue->fresh()->status)->toBe('open');
    });

    it('adds a comment, shows it and clears the field', function () {
        Livewire::test(IssueShow::class, ['number' => $this->issue->number])
            ->set('comment', '  Looks like the payment gateway  ')
            ->call('addComment')
            ->assertSet('comment', '')
            ->assertSee('Looks like the payment gateway')
            ->assertSee('You');

        $comment = IssueComment::query()->first();

        expect(IssueComment::query()->count())->toBe(1)
            ->and($comment->issue_id)->toBe($this->issue->id)
            ->and($comment->body)->toBe('Looks like the payment gateway')
            ->and($comment->author)->toBe('You');
    });

    it('uses the authenticated user as comment author', function () {
        $this->actingAs(new \Kalahroudi\Watch\Tests\Support\TestUser(['id' => 1, 'name' => 'Parisa']));

        Livewire::test(IssueShow::class, ['number' => $this->issue->number])
            ->set('comment', 'Taking a look')
            ->call('addComment')
            ->assertSee('Parisa');

        expect(IssueComment::query()->first()->author)->toBe('Parisa');
    });

    it('rejects an empty comment', function (string $body) {
        Livewire::test(IssueShow::class, ['number' => $this->issue->number])
            ->set('comment', $body)
            ->call('addComment');

        expect(IssueComment::query()->count())->toBe(0);
    })->with(['empty' => '', 'spaces' => '   ', 'newlines' => "\n\t\n"]);

    it('BUG: reports a validation error for an empty comment', function () {
        Livewire::test(IssueShow::class, ['number' => $this->issue->number])
            ->set('comment', '')
            ->call('addComment')
            ->assertHasErrors(['comment']);
    });

    it('keeps several comments in order', function () {
        $component = Livewire::test(IssueShow::class, ['number' => $this->issue->number]);

        $component->set('comment', 'first note')->call('addComment');
        $component->set('comment', 'second note')->call('addComment');

        $component->assertSeeInOrder(['first note', 'second note']);

        expect(IssueComment::query()->orderBy('id')->pluck('body')->all())->toBe(['first note', 'second note']);
    });

    it('only shows the comments of its own issue', function () {
        $other = makeIssue();
        IssueComment::create(['issue_id' => $other->id, 'author' => 'x', 'body' => 'belongs elsewhere']);

        Livewire::test(IssueShow::class, ['number' => $this->issue->number])->assertDontSee('belongs elsewhere');
    });

    it('does nothing for an unknown issue number', function () {
        Livewire::test(IssueShow::class, ['number' => 4242])
            ->assertSee('Issue not found.')
            ->call('resolve')
            ->call('ignore')
            ->call('reopen')
            ->call('saveAssignee')
            ->call('savePriority')
            ->set('comment', 'x')
            ->call('addComment')
            ->call('analyse');

        expect(IssueComment::query()->count())->toBe(0)->and($this->issue->fresh()->status)->toBe('open');
    });

    it('shows the exception message and stack frames of the last trace', function () {
        DashboardFixture::seed();

        $issue = Issue::query()->where('title', 'like', '%Boom while rendering posts')->firstOrFail();

        Livewire::test(IssueShow::class, ['number' => $issue->number])
            ->assertSee('Boom while rendering posts')
            ->assertSee('App\Posts::show()', false)
            ->assertSee('app/Posts.php:12', false)
            ->assertSee('GET /posts');
    });

    it('buckets recent occurrences into a sparkline series', function () {
        DashboardFixture::seed();

        $issue = Issue::query()->where('title', 'like', '%Boom while rendering posts')->firstOrFail();
        $series = Livewire::test(IssueShow::class, ['number' => $issue->number])->instance()->series();

        expect($series)->toHaveCount(48)->and(array_sum($series))->toBe(1);
    });

    it('renders the issue standalone at /watch/issues/{number} with a back link to the issues', function () {
        $this->get('/watch/issues/'.$this->issue->number)
            ->assertOk()
            ->assertSee('&larr; Issues', false)
            ->assertSee('Checkout is broken');
    });

    describe('AI analysis', function () {
        it('stores the analysis from the TriageAgent and renders it', function () {
            TriageAgent::fake([DashboardFixture::triageResponse()]);

            Livewire::test(IssueShow::class, ['number' => $this->issue->number])
                ->assertSee('Analyse with AI')
                ->call('analyse')
                ->assertSet('analysing', false)
                ->assertSet('aiHint', null)
                ->assertSee('Missing eager load on comments')
                ->assertSee('Post::with(&quot;comments&quot;)', false)
                ->assertSee('confidence 82%')
                ->assertSee('420 tokens')
                ->assertSee('TriageAgent · gpt-test')
                ->assertSee('Regenerate analysis')
                ->assertDontSee('Analyse with AI');

            expect($this->issue->fresh()->ai_analysis)->toBe([
                'root_cause' => 'Missing eager load on comments',
                'fix' => 'Post::with("comments")',
                'confidence' => 0.82,
                'model' => 'gpt-test',
                'input_tokens' => 300,
                'output_tokens' => 120,
            ]);
        });

        it('sends the issue to the agent', function () {
            TriageAgent::fake([DashboardFixture::triageResponse()]);

            Livewire::test(IssueShow::class, ['number' => $this->issue->number])->call('analyse');

            TriageAgent::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, 'Checkout is broken'));
        });

        it('renders a stored analysis on a fresh page load', function () {
            $this->issue->update(['ai_analysis' => ['root_cause' => 'Stored cause', 'fix' => 'Stored fix', 'confidence' => 0.5, 'model' => 'gpt-test', 'input_tokens' => 1, 'output_tokens' => 2]]);

            $this->get('/watch/issues/'.$this->issue->number)
                ->assertSee('Stored cause')
                ->assertSee('Stored fix')
                ->assertSee('Regenerate analysis');
        });

        it('replaces the analysis when regenerated', function () {
            TriageAgent::fake([
                DashboardFixture::triageResponse(['root_cause' => 'first cause', 'fix' => 'a', 'confidence' => 0.1]),
                DashboardFixture::triageResponse(['root_cause' => 'second cause', 'fix' => 'b', 'confidence' => 0.9]),
            ]);

            Livewire::test(IssueShow::class, ['number' => $this->issue->number])
                ->call('analyse')
                ->assertSee('first cause')
                ->call('analyse')
                ->assertSee('second cause')
                ->assertDontSee('first cause');
        });

        it('shows a hint instead of an error page when the agent fails', function () {
            TriageAgent::fake(fn () => throw new RuntimeException('provider exploded'));

            Livewire::test(IssueShow::class, ['number' => $this->issue->number])
                ->call('analyse')
                ->assertSet('analysing', false)
                ->assertSee('AI analysis failed: provider exploded');

            expect($this->issue->fresh()->ai_analysis)->toBeNull();
        });

        it('shows the disabled hint and never calls the agent when AI is disabled', function () {
            config(['watch.ai.enabled' => false]);
            TriageAgent::fake([DashboardFixture::triageResponse()]);

            Livewire::test(IssueShow::class, ['number' => $this->issue->number])
                ->assertSee('Watch AI is disabled')
                ->assertSee('WATCH_AI_ENABLED=true')
                ->call('analyse')
                ->assertSee('Watch AI is disabled');

            TriageAgent::assertNotPrompted(fn () => true);

            expect($this->issue->fresh()->ai_analysis)->toBeNull();
        });

        it('hints at the disabled state on the dashboard digest too', function () {
            config(['watch.ai.enabled' => false]);

            $this->get('/watch')->assertSee('Watch AI is disabled');
        });
    });
});
