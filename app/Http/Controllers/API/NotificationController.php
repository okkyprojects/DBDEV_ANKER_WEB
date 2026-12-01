<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Repositories\UserNotificationRepository;
use App\Traits\Response;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    private $notificationRepository;
    private $response;

    public function __construct(
        Response $response,
        UserNotificationRepository $notificationRepository
    ) {
        $this->response = $response;
        $this->notificationRepository = $notificationRepository;
    }

    public function index(Request $request)
    {
        $data = $this->notificationRepository->index($request);
        return $this->response->index($data);
    }

    public function unreadCount()
    {
        $data = $this->notificationRepository->unread_count();
        return $this->response->index($data);
    }

    public function read($uuid)
    {
        return $this->notificationRepository->read($uuid);
    }

    public function readAll()
    {
        return $this->notificationRepository->read_all();
    }
}
