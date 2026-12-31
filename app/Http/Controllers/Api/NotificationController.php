<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

class NotificationController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = $user->notifications()->orderByDesc('created_at');

        if ($request->boolean('unread')) {
            $query->whereNull('read_at');
        }

        $paginator = $query->paginate($this->perPage($request))->withQueryString();

        $paginator->through(fn (DatabaseNotification $n) => [
            'id' => $n->id,
            'type' => $n->data['type'] ?? $n->type,
            'title' => $n->data['title'] ?? null,
            'body' => $n->data['body'] ?? null,
            'data' => $n->data,
            'read_at' => $n->read_at?->toIso8601String(),
            'created_at' => $n->created_at?->toIso8601String(),
        ]);

        return $this->paginated($paginator, null, ['unread_count' => $user->unreadNotifications()->count()]);
    }

    public function read(Request $request, string $notification): JsonResponse
    {
        $model = $request->user()->notifications()->whereKey($notification)->firstOrFail();
        $model->markAsRead();

        return $this->message(__('api.messages.notifications_read'));
    }

    public function readAll(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications->markAsRead();

        return $this->message(__('api.messages.notifications_read'));
    }
}
