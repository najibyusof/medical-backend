<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class FamilyNotification extends Notification
{
    public function __construct(
        public string $type,
        public string $title,
        public string $body,
        public array $data = [],
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return array_merge($this->data, [
            'type' => $this->type,
            'title' => $this->title,
            'body' => $this->body,
        ]);
    }
}
