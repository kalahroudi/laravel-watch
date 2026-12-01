<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ ($title ?? 'Dashboard') }} · {{ config('app.name', 'Laravel') }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap">
    <link rel="stylesheet" href="{{ route('watch.css') }}">
    @livewireStyles
</head>
<body>
<div class="shell">
    <nav class="nav" aria-label="Primary">
        <div class="nav-brand">
            <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="#8B7CF6" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 7v5l3 2"></path></svg>
            <span class="nav-name">Watch</span>
            <span class="nav-badge">self-hosted</span>
        </div>

        <label class="nav-label" for="watch-app-select">Application</label>
        <select id="watch-app-select" class="nav-app" disabled>
            <option>{{ $appName }} · {{ $environment }}</option>
        </select>

        <div class="nav-head">Overview</div>
        <a href="{{ route('watch.dashboard') }}" class="nav-link {{ request()->routeIs('watch.dashboard') ? 'active' : '' }}">Dashboard</a>
        <a href="{{ route('watch.issues') }}" class="nav-link {{ request()->routeIs('watch.issues*') ? 'active' : '' }}">Issues <span class="nav-count">{{ number_format($openIssues) }}</span></a>

        <div class="nav-head">Events</div>
        @foreach ($eventNav as $item)
            <a href="{{ route('watch.events', ['type' => $item['type']]) }}"
               class="nav-link {{ request()->routeIs('watch.events') && request()->route('type') === $item['type'] ? 'active' : '' }}">
                {{ $item['label'] }} <span class="nav-count">{{ number_format($typeCounts[$item['type']] ?? 0) }}</span>
            </a>
        @endforeach

        <div class="nav-head">Laravel AI</div>
        <a href="{{ route('watch.ai') }}" class="nav-link {{ request()->routeIs('watch.ai') ? 'active' : '' }}">AI calls &amp; cost <span class="nav-count">{{ number_format($typeCounts['ai'] ?? 0) }}</span></a>
        <a href="{{ route('watch.ai') }}#ask" class="nav-link {{ request()->routeIs('watch.ai') ? 'active' : '' }}">Ask Watch</a>
    </nav>

    <main class="main">
        <header class="page-header">
            <div class="page-titles">
                @if ($back !== null)
                    <a href="{{ $back['href'] }}" class="back">&larr; {{ $back['label'] }}</a>
                @endif
                <h1>{{ $title ?? 'Dashboard' }}</h1>
                @isset($subtitle)
                    <span class="page-subtitle">{{ $subtitle }}</span>
                @endisset
            </div>
            <x-watch::period-switch :period="$period"/>
        </header>

        {{ $slot }}
    </main>
</div>
@livewireScripts
<script src="{{ route('watch.js') }}" defer></script>
</body>
</html>
