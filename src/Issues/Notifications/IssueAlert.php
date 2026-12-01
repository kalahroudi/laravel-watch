<?php

namespace Kalahroudi\Watch\Issues\Notifications;

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Kalahroudi\Watch\Storage\Models\Issue;

final class IssueAlert extends Notification
{
    public function __construct(public readonly Issue $issue) {}

    public function via(object $notifiable): array
    {
        if ($notifiable instanceof AnonymousNotifiable) {
            return array_values(array_filter(array_keys($notifiable->routes)));
        }

        $channels = ['mail', 'database'];

        if (self::slackSupported()) {
            $channels[] = 'slack';
        }

        return $channels;
    }

    public static function slackSupported(): bool
    {
        return class_exists(\Illuminate\Notifications\Messages\SlackMessage::class)
            || class_exists(\Illuminate\Notifications\Channels\SlackWebhookChannel::class);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('[Watch] '.$this->issue->displayNumber().': '.$this->issue->title)
            ->greeting($this->issue->displayNumber().' '.($this->issue->status === 'open' ? 'opened' : 'regressed'))
            ->line($this->issue->title)
            ->line('Type: '.$this->issue->type.' — priority '.$this->issue->priority)
            ->line('Occurrences: '.$this->issue->occurrences.' — affected users: '.$this->issue->users)
            ->action('View issue', url('/'.config('watch.path', 'watch').'/issues/'.$this->issue->number));
    }

    public function toSlack($notifiable)
    {
        $message = 'Watch: *'.$this->issue->displayNumber().'* '.($this->issue->status === 'open' ? 'opened' : 'regressed')
            .' — '.$this->issue->title
            .' ('.$this->issue->type.', occurrences: '.$this->issue->occurrences.')';

        if (class_exists(\Illuminate\Notifications\Messages\SlackMessage::class)) {
            $slack = \Illuminate\Notifications\Messages\SlackMessage::class;

            return (new $slack)->error()->text($message);
        }

        return $message;
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'issue_number' => $this->issue->number,
            'display_number' => $this->issue->displayNumber(),
            'title' => $this->issue->title,
            'type' => $this->issue->type,
            'priority' => $this->issue->priority,
            'status' => $this->issue->status,
            'occurrences' => $this->issue->occurrences,
            'users' => $this->issue->users,
        ];
    }

    public function toArray(object $notifiable): array
    {
        return $this->toDatabase($notifiable);
    }
}
