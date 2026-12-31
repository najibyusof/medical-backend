<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\FamilyNotification;
use Illuminate\Support\Facades\Notification;

class NotificationService
{
    public function toUser(User $user, string $type, string $title, string $body, array $data = []): void
    {
        Notification::send($user, new FamilyNotification($type, $title, $body, $data));
    }
}
