@props([
    'message',
    'hint' => 'Run php artisan watch:install and start sending traffic to record events.',
])

<div class="empty">
    <p class="empty-message">{{ $message }}</p>
    <code class="empty-hint">{{ $hint }}</code>
</div>
