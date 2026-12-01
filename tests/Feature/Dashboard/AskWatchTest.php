<?php

use Kalahroudi\Watch\Ai\Agents\AskWatchAgent;
use Kalahroudi\Watch\Livewire\AskWatch;
use Kalahroudi\Watch\Storage\Models\Insight;
use Kalahroudi\Watch\Tests\Support\DashboardFixture;
use Livewire\Livewire;

beforeEach(function () {
    app()['env'] = 'local';
});

afterEach(function () {
    app()['env'] = 'testing';
});

it('shows the faked answer and saves an Insight', function () {
    AskWatchAgent::fake([DashboardFixture::answer("  Two requests failed.\n", 40, 12)]);

    Livewire::test(AskWatch::class)
        ->set('question', 'What failed?')
        ->call('ask')
        ->assertSet('question', '')
        ->assertSet('error', null)
        ->assertSee('What failed?')
        ->assertSee('Two requests failed.')
        ->assertDontSee('Ask anything about what this app did');

    $insight = Insight::query()->first();

    expect(Insight::query()->count())->toBe(1)
        ->and($insight->kind)->toBe('answer')
        ->and($insight->title)->toBe('What failed?')
        ->and($insight->body)->toBe('Two requests failed.')
        ->and($insight->meta)->toBe(['model' => 'gpt-test', 'input_tokens' => 40, 'output_tokens' => 12]);
});

it('stores user and assistant messages in the thread', function () {
    AskWatchAgent::fake([DashboardFixture::answer('answer one')]);

    Livewire::test(AskWatch::class)
        ->set('question', 'question one')
        ->call('ask')
        ->assertSet('messages', [
            ['role' => 'user', 'content' => 'question one'],
            ['role' => 'assistant', 'content' => 'answer one'],
        ]);
});

it('sends the typed question to the agent', function () {
    AskWatchAgent::fake([DashboardFixture::answer('ok')]);

    Livewire::test(AskWatch::class)->set('question', '  how many jobs failed?  ')->call('ask');

    AskWatchAgent::assertPrompted(fn ($prompt): bool => $prompt->prompt === 'how many jobs failed?');
});

it('rejects an empty question without calling the agent', function (string $question) {
    AskWatchAgent::fake([DashboardFixture::answer('never')]);

    Livewire::test(AskWatch::class)
        ->set('question', $question)
        ->call('ask')
        ->assertSet('messages', [])
        ->assertSet('error', null)
        ->assertSee('Ask anything about what this app did');

    AskWatchAgent::assertNotPrompted(fn () => true);

    expect(Insight::query()->count())->toBe(0);
})->with(['empty' => '', 'spaces' => '    ', 'newline' => "\n"]);

it('keeps the conversation history and sends it with the next question', function () {
    AskWatchAgent::fake([DashboardFixture::answer('answer one'), DashboardFixture::answer('answer two')]);

    $component = Livewire::test(AskWatch::class)
        ->set('question', 'question one')
        ->call('ask')
        ->set('question', 'question two')
        ->call('ask');

    $component
        ->assertSeeInOrder(['question one', 'answer one', 'question two', 'answer two'])
        ->assertSet('messages', [
            ['role' => 'user', 'content' => 'question one'],
            ['role' => 'assistant', 'content' => 'answer one'],
            ['role' => 'user', 'content' => 'question two'],
            ['role' => 'assistant', 'content' => 'answer two'],
        ]);

    AskWatchAgent::assertPrompted(function ($prompt): bool {
        if ($prompt->prompt !== 'question two') {
            return false;
        }

        $history = collect($prompt->messages ?? [])->map(fn ($message) => $message->role->value.': '.$message->content)->all();

        return $history === ['user: question one', 'assistant: answer one'];
    });

    expect(Insight::query()->count())->toBe(2);
});

it('answers preset questions by index', function () {
    AskWatchAgent::fake([DashboardFixture::answer('deploy was fine')]);

    $component = Livewire::test(AskWatch::class);
    $preset = $component->instance()->presets()[0];

    $component
        ->assertSee($preset)
        ->call('askPreset', 0)
        ->assertSee('deploy was fine');

    AskWatchAgent::assertPrompted(fn ($prompt): bool => $prompt->prompt === $preset);

    expect(Insight::query()->first()->title)->toBe($preset);
});

it('ignores an unknown preset index', function () {
    AskWatchAgent::fake([DashboardFixture::answer('never')]);

    Livewire::test(AskWatch::class)->call('askPreset', 99)->assertSet('messages', []);

    AskWatchAgent::assertNotPrompted(fn () => true);
});

it('shows an empty-answer placeholder when the model returns nothing', function () {
    AskWatchAgent::fake([DashboardFixture::answer('   ')]);

    Livewire::test(AskWatch::class)->set('question', 'hello?')->call('ask')->assertSee('(empty answer)');
});

it('surfaces agent failures as a hint and keeps the question in the thread', function () {
    AskWatchAgent::fake(fn () => throw new RuntimeException('provider exploded'));

    Livewire::test(AskWatch::class)
        ->set('question', 'will this fail?')
        ->call('ask')
        ->assertSee('AI request failed: provider exploded')
        ->assertSee('will this fail?');

    expect(Insight::query()->count())->toBe(0);
});

it('clears a previous error once a question succeeds', function () {
    $calls = 0;

    AskWatchAgent::fake(function () use (&$calls) {
        if ($calls++ === 0) {
            throw new RuntimeException('flaky');
        }

        return DashboardFixture::answer('recovered');
    });

    Livewire::test(AskWatch::class)
        ->set('question', 'one')->call('ask')
        ->assertSee('AI request failed: flaky')
        ->set('question', 'two')->call('ask')
        ->assertSet('error', null)
        ->assertSee('recovered')
        ->assertDontSee('AI request failed');
});

it('shows the disabled hint and does not call the agent when AI is disabled', function () {
    config(['watch.ai.enabled' => false]);
    AskWatchAgent::fake([DashboardFixture::answer('never')]);

    Livewire::test(AskWatch::class)
        ->set('question', 'anyone there?')
        ->call('ask')
        ->assertSee('Watch AI is disabled')
        ->assertSet('messages', []);

    AskWatchAgent::assertNotPrompted(fn () => true);

    expect(Insight::query()->count())->toBe(0);
});

it('resets the chat on the watch-reset-chat event', function () {
    AskWatchAgent::fake([DashboardFixture::answer('answer')]);

    Livewire::test(AskWatch::class)
        ->set('question', 'question')
        ->call('ask')
        ->dispatch('watch-reset-chat')
        ->assertSet('messages', [])
        ->assertSet('error', null)
        ->assertSee('Ask anything about what this app did');
});

it('is embedded on the AI page and renders its form over http', function () {
    $this->get('/watch/ai')
        ->assertOk()
        ->assertSee('Ask Watch')
        ->assertSee('Which jobs fail most?')
        ->assertSee('wire:submit="ask"', false)
        ->assertSee('Ask anything about what this app did');
});
