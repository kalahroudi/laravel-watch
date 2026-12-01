<?php

namespace Kalahroudi\Watch\Livewire;

use Illuminate\Contracts\View\View;
use Kalahroudi\Watch\Ai\Ai;
use Kalahroudi\Watch\Ai\Agents\AskWatchAgent;
use Kalahroudi\Watch\Livewire\Concerns\ListensForRefresh;
use Kalahroudi\Watch\Storage\Models\Insight;
use Laravel\Ai\Messages\Message;
use Livewire\Attributes\On;
use Livewire\Component;
use Throwable;

final class AskWatch extends Component
{
    use ListensForRefresh;

    public string $question = '';

    /**
     * @var list<array{role: string, content: string}>
     */
    public array $messages = [];

    public ?string $error = null;

    /**
     * Suggested prompts rendered as chips.
     *
     * @return list<string>
     */
    public function presets(): array
    {
        return [
            'Summarise the last deploy',
            'Which jobs fail most?',
            'Most expensive AI agent this week',
        ];
    }

    /**
     * Ask a preset question by index (avoids passing strings from markup).
     */
    public function askPreset(int $index): void
    {
        $preset = $this->presets()[$index] ?? null;

        if ($preset !== null) {
            $this->ask($preset);
        }
    }

    public function ask(?string $preset = null): void
    {
        $text = trim($preset ?? $this->question);

        if ($text === '') {
            return;
        }

        if (! Ai::enabled()) {
            $this->error = 'Watch AI is disabled — install laravel/ai or set WATCH_AI_ENABLED=true.';

            return;
        }

        $this->error = null;
        $this->question = '';

        $history = $this->messages;

        $this->messages[] = ['role' => 'user', 'content' => $text];

        $agent = new AskWatchAgent;

        $past = array_map(
            fn (array $message): Message => new Message($message['role'], $message['content']),
            $history,
        );

        try {
            if ($past !== []) {
                $agent->withMessages($past);
            }

            $response = $agent->prompt(
                $text,
                provider: config('watch.ai.provider'),
                model: config('watch.ai.model'),
            );

            $answer = trim((string) $response->text);

            $this->messages[] = ['role' => 'assistant', 'content' => $answer === '' ? '(empty answer)' : $answer];

            Insight::create([
                'kind' => 'answer',
                'title' => mb_substr($text, 0, 120),
                'body' => $answer,
                'meta' => [
                    'model' => $response->meta->model,
                    'input_tokens' => $response->usage->inputTokens ?? 0,
                    'output_tokens' => $response->usage->outputTokens ?? 0,
                ],
            ]);
        } catch (Throwable $e) {
            $this->error = 'AI request failed: '.$e->getMessage();
        }
    }

    #[On('watch-reset-chat')]
    public function resetChat(): void
    {
        $this->messages = [];
        $this->error = null;
    }

    public function render(): View
    {
        return view('watch::livewire.ask-watch', ['aiEnabled' => Ai::enabled()]);
    }
}
