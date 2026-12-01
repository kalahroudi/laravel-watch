<?php

namespace Kalahroudi\Watch\Livewire;

use Illuminate\Contracts\View\View;
use Kalahroudi\Watch\Ai\Ai;
use Kalahroudi\Watch\Livewire\Concerns\FormatsValues;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Storage\Metrics;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

abstract class Page extends Component
{
    use FormatsValues;

    public const PERIODS = ['1h', '24h', '7d', '30d'];

    #[Url]
    public string $period = '24h';

    abstract protected function viewName(): string;

    /**
     * Page heading and browser tab title shown by the layout.
     */
    abstract protected function title(): string;

    /**
     * @return array<string, mixed>
     */
    protected function viewData(): array
    {
        return [];
    }

    /**
     * Data handed to the layout: navigation counts, labels and back links.
     *
     * @return array<string, mixed>
     */
    protected function layoutData(): array
    {
        return [
            'title' => $this->title(),
            'period' => $this->period,
            'appName' => (string) config('app.name', 'Laravel'),
            'environment' => (string) app()->environment(),
            'eventNav' => $this->eventNav(),
            'typeCounts' => $this->typeCounts(),
            'openIssues' => $this->metrics()->openIssues(),
            'aiEnabled' => Ai::enabled(),
            'back' => $this->back(),
        ];
    }

    public function render(): View
    {
        return view($this->viewName(), $this->viewData())
            ->layout('watch::layout', $this->layoutData());
    }

    /**
     * Optional back link rendered in the page header.
     *
     * @return array{href: string, label: string}|null
     */
    protected function back(): ?array
    {
        $route = request()->route()?->getName();

        if ($route === null || $route === 'watch.dashboard') {
            return null;
        }

        return ['href' => route('watch.dashboard'), 'label' => 'Dashboard'];
    }

    protected function metrics(): Metrics
    {
        return new Metrics;
    }

    /**
     * @return list<array{type: string, label: string}>
     */
    private function eventNav(): array
    {
        $nav = [];

        foreach (Entry::TYPES as $type) {
            $nav[] = ['type' => $type, 'label' => $this->typeLabel($type)];
        }

        return $nav;
    }

    public function typeLabel(string $type): string
    {
        $labels = [
            Entry::TYPE_REQUEST => 'Requests',
            Entry::TYPE_OUTGOING_REQUEST => 'Outgoing requests',
            Entry::TYPE_JOB => 'Jobs',
            Entry::TYPE_QUERY => 'Queries',
            Entry::TYPE_CACHE => 'Cache',
            Entry::TYPE_MAIL => 'Mail',
            Entry::TYPE_NOTIFICATION => 'Notifications',
            Entry::TYPE_COMMAND => 'Commands',
            Entry::TYPE_SCHEDULED_TASK => 'Scheduled tasks',
            Entry::TYPE_LOG => 'Logs',
            Entry::TYPE_EXCEPTION => 'Exceptions',
            Entry::TYPE_AI => 'AI calls',
        ];

        return $labels[$type] ?? ucfirst($type);
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function typeCounts(): array
    {
        return $this->metrics()->typeCounts($this->period);
    }
}
