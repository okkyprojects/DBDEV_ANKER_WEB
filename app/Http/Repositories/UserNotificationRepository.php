<?php

namespace App\Http\Repositories;

use App\Models\UserNotification;
use App\Traits\Response;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Inbox notifikasi milik user yang sedang login (dipakai API aplikasi).
 */
class UserNotificationRepository
{
    private $response;
    private $notification;

    public function __construct(Response $response, UserNotification $notification)
    {
        $this->response = $response;
        $this->notification = $notification;
    }

    private function mine()
    {
        return $this->notification->where('user_id', Auth::id());
    }

    public function index(Request $request)
    {
        $query = $this->mine();

        if ($request->has('is_read') && in_array((string) $request->input('is_read'), ['0', '1'], true)) {
            $query->where('is_read', (int) $request->input('is_read'));
        }

        if ($request->filled('type')) {
            $query->where('type', $request->input('type'));
        }

        return $query->orderByDesc('created_at')->paginate(10);
    }

    public function unread_count()
    {
        return [
            'unread' => $this->mine()->where('is_read', 0)->count(),
        ];
    }

    public function read($uuid)
    {
        $notification = $this->mine()->where('uuid', $uuid)->first();

        if (!$notification) {
            return $this->response->notFound();
        }

        if (!$notification->is_read) {
            $notification->update([
                'is_read' => 1,
                'read_at' => Carbon::now(),
            ]);
        }

        return $this->response->update($notification);
    }

    public function read_all()
    {
        $updated = $this->mine()->where('is_read', 0)->update([
            'is_read' => 1,
            'read_at' => Carbon::now(),
        ]);

        return $this->response->update([
            'updated' => $updated,
        ]);
    }
}
