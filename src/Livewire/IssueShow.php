<?php

namespace Kalahroudi\Watch\Livewire;

use Illuminate\Support\Collection;
use Kalahroudi\Watch\Ai\Ai;
use Kalahroudi\Watch\Ai\Triage;
use Kalahroudi\Watch\Livewire\Concerns\ListensForRefresh;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Storage\Metrics;
use Kalahroudi\Watch\Storage\Models\Event;
use Kalahroudi\Watch\Storage\Models\Issue;
use Kalahroudi\Watch\Storage\Models\IssueComment;
use Livewire\Attributes\Computed;
use Throwable;

final class IssueShow extends Page
{
    use ListensForRefresh;

    public ?int $number = null;

    public string $assignee = '';

    public string $priority = 'medium';

    public string $comment = '';

    public ?string $aiHint = null;

    public bool $analysing = false;

    public function mount(?int $number = null): void
    {
        $this->number = $number;

        $issue = $this->issue();

        if ($issue !== null) {
            $this->assignee = (string) $issue->assignee;
            $this->priority = (string) $issue->priority;
        }
    }

    protected function viewName(): string
    {
        return 'watch::livewire.issue-show';
    }

    protected function title(): string
    {
        $issue = $this->issue();

        return $issue === null
            ? 'Issue'
            : $issue->displayNumber().' · '.$issue->title;
    }

    protected function back(): ?array
    {
        if (request()->route()?->getName() === 'watch.issues.show') {
            return ['href' => route('watch.issues'), 'label' => 'Issues'];
        }

        return parent::back();
    }

    public function standalone(): bool
    {
        return request()->route()?->getName() === 'watch.issues.show';
    }

    #[Computed]
    public function issue(): ?Issue
    {
        if ($this->number === null) {
            return null;
        }

        return Issue::query()->where('number', $this->number)->first();
    }

    /**
     * Recent occurrences of the issue's source events, bucketed across the
     * selected period.
     *
     * @return list<int>
     */
    #[Computed]
    public function series(): array
    {
        $issue = $this->issue();

        if ($issue === null) {
            return [];
        }

        $match = $this->eventMatch($issue);

        if ($match === null) {
            return [];
        }

        $buckets = 48;
        $windowMs = Metrics::windowMs($this->period);
        $start = (int) round(microtime(true) * 1000) - $windowMs;
        $bucketMs = max(1, intdiv($windowMs, $buckets));

        $rows = Event::query()
            ->where('type', $match['type'])
            ->where('name', $match['name'])
            ->where('occurred_at', '>=', $start)
            ->pluck('occurred_at');

        $series = array_fill(0, $buckets, 0);

        foreach ($rows as $occurredAt) {
            $index = intdiv(max(0, (int) $occurredAt - $start), $bucketMs);
            $series[min($buckets - 1, $index)]++;
        }

        return $series;
    }

    /**
     * Message of the last exception recorded in the issue's latest trace.
     */
    #[Computed]
    public function exceptionMessage(): ?string
    {
        $exception = $this->exceptionEvent();

        if ($exception === null) {
            return null;
        }

        $message = (string) ($exception->payload['message'] ?? '');

        return $message === '' ? null : $message;
    }

    /**
     * @return list<array{fn: string, at: string, app: bool}>
     */
    #[Computed]
    public function frames(): array
    {
        $exception = $this->exceptionEvent();

        if ($exception === null) {
            return [];
        }

        $basePath = base_path();

        return collect((array) ($exception->payload['trace'] ?? []))
            ->take(8)
            ->map(fn (array $frame): array => [
                'fn' => trim(($frame['class'] ?? '').'::'.($frame['function'] ?? '').'()', ':'),
                'at' => $this->shortFile((string) ($frame['file'] ?? ''), $basePath).':'.($frame['line'] ?? '?'),
                'app' => (bool) ($frame['is_app'] ?? false),
            ])
            ->all();
    }

    /**
     * Name of the execution the issue was last seen in (route, job, command).
     */
    #[Computed]
    public function where(): string
    {
        $issue = $this->issue();

        if ($issue === null || ! is_string($issue->last_trace_id) || $issue->last_trace_id === '') {
            return '';
        }

        $root = Event::query()
            ->where('trace_id', $issue->last_trace_id)
            ->whereIn('type', [Entry::TYPE_REQUEST, Entry::TYPE_JOB, Entry::TYPE_COMMAND, Entry::TYPE_SCHEDULED_TASK])
            ->orderBy('offset_ms')
            ->first(['name']);

        return (string) ($root?->name ?? '');
    }

    /**
     * @return Collection<int, IssueComment>
     */
    #[Computed]
    public function comments(): Collection
    {
        $issue = $this->issue();

        if ($issue === null) {
            return collect();
        }

        return IssueComment::query()
            ->where('issue_id', $issue->id)
            ->orderBy('created_at')
            ->get();
    }

    public function resolve(): void
    {
        $issue = $this->issue();

        if ($issue === null) {
            return;
        }

        $issue->status = 'resolved';
        $issue->resolved_at = now();
        $issue->save();

        $this->refreshIssue();
    }

    public function ignore(): void
    {
        $issue = $this->issue();

        if ($issue === null) {
            return;
        }

        $issue->status = 'ignored';
        $issue->save();

        $this->refreshIssue();
    }

    public function reopen(): void
    {
        $issue = $this->issue();

        if ($issue === null) {
            return;
        }

        $issue->status = 'open';
        $issue->resolved_at = null;
        $issue->save();

        $this->refreshIssue();
    }

    public function saveAssignee(): void
    {
        $issue = $this->issue();

        if ($issue === null) {
            return;
        }

        $issue->assignee = trim($this->assignee) === '' ? null : trim($this->assignee);
        $issue->save();

        $this->refreshIssue();
    }

    public function savePriority(): void
    {
        $issue = $this->issue();

        if ($issue === null || ! in_array($this->priority, ['low', 'medium', 'high'], true)) {
            return;
        }

        $issue->priority = $this->priority;
        $issue->save();

        $this->refreshIssue();
    }

    public function addComment(): void
    {
        $this->comment = trim($this->comment);

        $this->validate(['comment' => ['required', 'string', 'max:5000']]);

        $issue = $this->issue();
        $body = $this->comment;

        if ($issue === null) {
            return;
        }

        IssueComment::create([
            'issue_id' => $issue->id,
            'author' => (string) (auth()->user()?->name ?? 'You'),
            'body' => $body,
        ]);

        $this->comment = '';

        unset($this->comments);
    }

    /**
     * Run the TriageAgent and store the structured analysis. Failures are
     * surfaced as a muted hint, never as an error page.
     */
    public function analyse(): void
    {
        $issue = $this->issue();

        if ($issue === null || $this->analysing) {
            return;
        }

        if (! Ai::enabled()) {
            $this->aiHint = 'Watch AI is disabled — install laravel/ai or set WATCH_AI_ENABLED=true.';

            return;
        }

        $this->analysing = true;
        $this->aiHint = null;

        try {
            app(Triage::class)->analyse($issue);

            $this->refreshIssue();
        } catch (Throwable $e) {
            $this->aiHint = 'AI analysis failed: '.$e->getMessage();
        } finally {
            $this->analysing = false;
        }
    }

    private function refreshIssue(): void
    {
        unset($this->issue, $this->comments);
    }

    /**
     * @return array{type: string, name: string}|null
     */
    private function eventMatch(Issue $issue): ?array
    {
        return match ($issue->type) {
            'exception' => ['type' => Entry::TYPE_EXCEPTION, 'name' => $this->before($issue->title, ': ')],
            'performance' => ['type' => Entry::TYPE_REQUEST, 'name' => $this->before($issue->title, ' took ')],
            'job' => ['type' => Entry::TYPE_JOB, 'name' => $this->between($issue->title, 'Job ', ' failed')],
            'query' => ['type' => Entry::TYPE_QUERY, 'name' => $this->queryName($issue->title)],
            default => null,
        };
    }

    private function queryName(string $title): ?string
    {
        if (str_starts_with($title, 'Slow query')) {
            $name = $this->after($title, ': ');

            return $name === null || $name === '' ? null : $name;
        }

        if (str_starts_with($title, 'Possible N+1: ')) {
            $name = $this->between($title, 'Possible N+1: ', ' ran ');

            return $name === null || $name === '' ? null : $name;
        }

        return null;
    }

    private function before(string $value, string $needle): string
    {
        $position = mb_strpos($value, $needle);

        return $position === false ? $value : mb_substr($value, 0, $position);
    }

    private function after(string $value, string $needle): ?string
    {
        $position = mb_strpos($value, $needle);

        return $position === false ? null : mb_substr($value, $position + mb_strlen($needle));
    }

    private function between(string $value, string $start, string $end): ?string
    {
        $startPos = mb_strpos($value, $start);

        if ($startPos === false) {
            return null;
        }

        $rest = mb_substr($value, $startPos + mb_strlen($start));

        return $this->before($rest, $end);
    }

    private function exceptionEvent(): ?Event
    {
        $issue = $this->issue();

        if ($issue === null || ! is_string($issue->last_trace_id) || $issue->last_trace_id === '') {
            return null;
        }

        return Event::query()
            ->where('trace_id', $issue->last_trace_id)
            ->where('type', Entry::TYPE_EXCEPTION)
            ->orderByDesc('occurred_at')
            ->first();
    }

    private function shortFile(string $file, string $basePath): string
    {
        if ($file === '') {
            return '?';
        }

        if (str_contains($file, '/vendor/')) {
            return 'vendor/…/'.basename($file);
        }

        return str_starts_with($file, $basePath) ? ltrim(substr($file, strlen($basePath)), '/') : $file;
    }
}
