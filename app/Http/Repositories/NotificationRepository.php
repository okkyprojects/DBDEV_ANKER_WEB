<?php

namespace App\Http\Repositories;

use App\Models\DeviceToken;
use App\Models\User;
use App\Models\UserNotification;
use App\Traits\Response;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response as HttpResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class NotificationRepository
{
    public const TARGETS = [
        'all' => 'general',
        'active' => 'active_user',
        'inactive' => 'inactive_user',
    ];

    private $response;
    private $deviceToken;
    private $user;
    private $userNotification;

    public function __construct(Response $response, DeviceToken $deviceToken, User $user, UserNotification $userNotification)
    {
        $this->response = $response;
        $this->deviceToken = $deviceToken;
        $this->user = $user;
        $this->userNotification = $userNotification;
    }

    private function validate(): array
    {
        return [
            'title' => 'required|string|max:255',
            'body' => 'required|string|max:1000',
            'target' => 'required|in:' . implode(',', array_keys(self::TARGETS)),
            'days' => 'required_unless:target,all|nullable|integer|min:1',
        ];
    }

    public function summary()
    {
        return [
            'total_recipient' => $this->recipients()->count(),
            'total_device' => $this->deviceToken->count(),
            'total_user' => $this->deviceToken->distinct('user_id')->count('user_id'),
        ];
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), $this->validate());
        if ($validator->fails()) {
            throw ValidationException::withMessages($validator->errors()->toArray());
        }

        $target = $request->input('target');
        $users = $this->recipients($target, (int) $request->input('days'));

        return $this->broadcast($users, $request->input('title'), $request->input('body'), [
            'type' => self::TARGETS[$target],
        ]);
    }

    public function send_to_all($title, $body, array $data = [])
    {
        return $this->broadcast($this->recipients(), $title, $body, $data);
    }

    /**
     * Penerima notifikasi (semua user kecuali admin).
     *
     * - all      : semua user
     * - active   : user yang bertransaksi dalam X hari terakhir
     * - inactive : user yang tidak bertransaksi selama X hari terakhir
     */
    public function recipients(string $target = 'all', ?int $days = null): Builder
    {
        $query = $this->user->newQuery()->whereDoesntHave('roles', function ($q) {
            $q->where('name', 'admin');
        });

        if ($target === 'all') {
            return $query;
        }

        $since = Carbon::now()->subDays($days ?: 30);
        $activeUserIds = function ($q) use ($since) {
            $q->select('user_id')
                ->from('transactions')
                ->whereNotNull('user_id')
                ->where('created_at', '>=', $since);
        };

        return $target === 'active'
            ? $query->whereIn('id', $activeUserIds)
            : $query->whereNotIn('id', $activeUserIds);
    }

    /**
     * Simpan notifikasi ke inbox masing-masing user, lalu kirim push ke perangkat mereka.
     */
    public function broadcast(Builder $users, $title, $body, array $data = [])
    {
        $type = $data['type'] ?? 'general';
        $extra = Arr::except($data, 'type');
        $userIds = $users->pluck('id')->all();

        $devices = collect(array_chunk($userIds, 1000))->flatMap(function ($chunk) {
            return $this->deviceToken->whereIn('user_id', $chunk)->get(['user_id', 'device_token']);
        });

        // Cek kredensial Firebase sebelum menyimpan, supaya notifikasi tidak tersimpan ganda saat admin mengirim ulang
        if ($devices->isNotEmpty()) {
            $this->accessToken();
        }

        $now = Carbon::now();
        $notificationUuids = [];

        foreach (array_chunk($userIds, 500) as $chunk) {
            $rows = [];
            foreach ($chunk as $userId) {
                $uuid = (string) Str::uuid();
                $notificationUuids[$userId] = $uuid;
                $rows[] = [
                    'uuid' => $uuid,
                    'user_id' => $userId,
                    'title' => $title,
                    'body' => $body,
                    'type' => $type,
                    'data' => empty($extra) ? null : json_encode($extra),
                    'is_read' => false,
                    'read_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            $this->userNotification->insert($rows);
        }

        // Sertakan uuid notifikasi milik user di payload push, agar aplikasi bisa menandainya sudah dibaca
        $tokenData = $devices->mapWithKeys(function ($device) use ($notificationUuids) {
            return [$device->device_token => ['notification_uuid' => $notificationUuids[$device->user_id] ?? '']];
        })->all();

        $result = $this->send(
            $devices->pluck('device_token')->all(),
            $title,
            $body,
            array_merge(['type' => $type], $extra),
            $tokenData
        );
        $result['recipients'] = count($userIds);

        return $result;
    }

    /**
     * @param array $tokenData data tambahan per token, mis. [token => ['notification_uuid' => ...]]
     */
    public function send(array $tokens, $title, $body, array $data = [], array $tokenData = [])
    {
        $result = [
            'total' => count($tokens),
            'success' => 0,
            'failure' => 0,
        ];

        if (empty($tokens)) {
            return $result;
        }

        $accessToken = $this->accessToken();
        $url = 'https://fcm.googleapis.com/v1/projects/' . config('services.firebase.project_id') . '/messages:send';
        $invalidTokens = [];

        // FCM HTTP v1 hanya menerima 1 token per request, jadi dikirim paralel per 100 token
        foreach (array_chunk($tokens, 100) as $chunk) {
            $responses = Http::pool(function (Pool $pool) use ($chunk, $url, $accessToken, $title, $body, $data, $tokenData) {
                foreach ($chunk as $token) {
                    $payload = array_merge($data, $tokenData[$token] ?? []);
                    $pool->as($token)
                        ->withToken($accessToken)
                        ->post($url, ['message' => $this->message($token, $title, $body, $payload)]);
                }
            });

            foreach ($responses as $token => $response) {
                if ($response instanceof HttpResponse && $response->successful()) {
                    $result['success']++;
                    continue;
                }

                $result['failure']++;

                // 404 = token sudah tidak terdaftar (app di-uninstall / token kadaluarsa)
                if ($response instanceof HttpResponse && $response->status() === 404) {
                    $invalidTokens[] = $token;
                } else {
                    Log::warning('Firebase send FAILED', [
                        'response' => $response instanceof HttpResponse ? $response->body() : (string) $response,
                    ]);
                }
            }
        }

        if (!empty($invalidTokens)) {
            $this->deviceToken->whereIn('device_token', $invalidTokens)->delete();
        }

        return $result;
    }

    private function message($token, $title, $body, array $data = []): array
    {
        $message = [
            'token' => $token,
            'notification' => [
                'title' => $title,
                'body' => $body,
            ],
            'android' => [
                'priority' => 'high',
                'notification' => [
                    'sound' => 'default',
                ],
            ],
            'apns' => [
                'payload' => [
                    'aps' => [
                        'sound' => 'default',
                    ],
                ],
            ],
        ];

        // FCM hanya menerima value string pada data
        if (!empty($data)) {
            $message['data'] = array_map('strval', $data);
        }

        if (config('services.firebase.android_channel_id')) {
            $message['android']['notification']['channel_id'] = config('services.firebase.android_channel_id');
        }

        return $message;
    }

    private function accessToken()
    {
        return Cache::remember('firebase_access_token', 3000, function () {
            $projectId = config('services.firebase.project_id');
            $clientEmail = config('services.firebase.client_email');
            $privateKey = str_replace('\n', "\n", (string) config('services.firebase.private_key'));

            if (!$projectId || !$clientEmail || !openssl_pkey_get_private($privateKey)) {
                throw ValidationException::withMessages([
                    'firebase' => ['Konfigurasi Firebase belum lengkap. Cek FIREBASE_PROJECT_ID, FIREBASE_CLIENT_EMAIL dan FIREBASE_PRIVATE_KEY di .env'],
                ]);
            }

            $now = time();
            $header = $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
            $payload = $this->base64UrlEncode(json_encode([
                'iss' => $clientEmail,
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token',
                'iat' => $now,
                'exp' => $now + 3600,
            ]));

            openssl_sign($header . '.' . $payload, $signature, $privateKey, OPENSSL_ALGO_SHA256);
            $jwt = $header . '.' . $payload . '.' . $this->base64UrlEncode($signature);

            $response = Http::asForm()->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ]);

            if ($response->failed() || !$response->json('access_token')) {
                Log::error('Firebase access token FAILED', [
                    'response' => $response->body(),
                ]);

                throw ValidationException::withMessages([
                    'firebase' => ['Gagal autentikasi ke Firebase, cek kredensial service account.'],
                ]);
            }

            return $response->json('access_token');
        });
    }

    private function base64UrlEncode($value)
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
