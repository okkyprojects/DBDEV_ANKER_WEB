<?php

namespace Tests\Feature;

use App\Http\Repositories\NotificationRepository;
use App\Models\DeviceToken;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserNotificationTest extends TestCase
{
    // Semua perubahan di-rollback setelah tiap test, data database lokal tidak tersentuh
    use DatabaseTransactions;

    private function createTransaction(User $user, $createdAt): void
    {
        DB::table('transactions')->insert([
            'uuid' => (string) Str::uuid(),
            'transaction_code' => 'TEST-' . Str::upper(Str::random(10)),
            'user_id' => $user->id,
            'total_price' => 10000,
            'admin_fee' => 0,
            'grand_total' => 10000,
            'status' => 4,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    private function createNotification(User $user, array $attributes = []): UserNotification
    {
        return UserNotification::forceCreate(array_merge([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'title' => 'Judul',
            'body' => 'Isi notifikasi',
            'type' => 'general',
            'is_read' => 0,
        ], $attributes));
    }

    public function test_recipients_are_filtered_by_target_and_exclude_admin(): void
    {
        $activeUser = User::factory()->create();
        $inactiveUser = User::factory()->create();
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin', 'web'));

        $this->createTransaction($activeUser, now()->subDays(5));
        $this->createTransaction($inactiveUser, now()->subDays(60));

        $repository = app(NotificationRepository::class);

        $all = $repository->recipients('all')->pluck('id');
        $active = $repository->recipients('active', 30)->pluck('id');
        $inactive = $repository->recipients('inactive', 30)->pluck('id');

        $this->assertTrue($all->contains($activeUser->id));
        $this->assertTrue($all->contains($inactiveUser->id));
        $this->assertFalse($all->contains($admin->id));

        $this->assertTrue($active->contains($activeUser->id));
        $this->assertFalse($active->contains($inactiveUser->id));
        $this->assertFalse($active->contains($admin->id));

        $this->assertTrue($inactive->contains($inactiveUser->id));
        $this->assertFalse($inactive->contains($activeUser->id));
        $this->assertFalse($inactive->contains($admin->id));
    }

    public function test_active_and_inactive_target_require_days(): void
    {
        $this->expectException(ValidationException::class);

        app(NotificationRepository::class)->store(new Request([
            'title' => 'Judul',
            'body' => 'Isi',
            'target' => 'active',
        ]));
    }

    public function test_broadcast_saves_notification_per_user_and_sends_push(): void
    {
        config(['services.firebase.project_id' => 'test-project']);
        Cache::put('firebase_access_token', 'fake-access-token', 60);
        Http::fake([
            'fcm.googleapis.com/*' => Http::response(['name' => 'projects/test-project/messages/1'], 200),
        ]);

        $withDevice = User::factory()->create();
        $withoutDevice = User::factory()->create();
        DeviceToken::create(['user_id' => $withDevice->id, 'device_token' => 'device-token-test']);

        $result = app(NotificationRepository::class)->broadcast(
            User::whereIn('id', [$withDevice->id, $withoutDevice->id]),
            'Promo Akhir Tahun',
            'Diskon 30%',
            ['type' => 'promo', 'promo_uuid' => 'promo-123']
        );

        $this->assertSame(2, $result['recipients']);
        $this->assertSame(1, $result['total']);
        $this->assertSame(1, $result['success']);

        $notification = UserNotification::where('user_id', $withDevice->id)->first();
        $this->assertNotNull($notification);
        $this->assertSame('promo', $notification->type);
        $this->assertSame(0, $notification->is_read);
        $this->assertSame(['promo_uuid' => 'promo-123'], $notification->data);
        $this->assertTrue(UserNotification::where('user_id', $withoutDevice->id)->exists());

        Http::assertSent(function ($request) use ($notification) {
            $data = $request['message']['data'] ?? [];

            return ($data['notification_uuid'] ?? null) === $notification->uuid
                && ($data['type'] ?? null) === 'promo'
                && ($data['promo_uuid'] ?? null) === 'promo-123';
        });
    }

    public function test_user_can_list_and_mark_notifications_as_read(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        $first = $this->createNotification($user, ['created_at' => now()->subMinutes(3)]);
        $this->createNotification($user, ['created_at' => now()->subMinutes(2)]);
        $this->createNotification($user, ['type' => 'promo', 'created_at' => now()->subMinute()]);
        $otherNotification = $this->createNotification($otherUser);

        Sanctum::actingAs($user);

        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.data.0.type', 'promo');

        $this->getJson('/api/notifications?type=promo')->assertJsonPath('data.total', 1);
        $this->getJson('/api/notifications/unread-count')->assertJsonPath('data.unread', 3);

        $this->postJson("/api/notifications/{$first->uuid}/read")
            ->assertOk()
            ->assertJsonPath('data.is_read', 1);
        $this->assertNotNull($first->fresh()->read_at);

        $this->getJson('/api/notifications?is_read=0')->assertJsonPath('data.total', 2);
        $this->getJson('/api/notifications?is_read=1')->assertJsonPath('data.total', 1);

        // Notifikasi milik user lain tidak bisa diakses
        $this->postJson("/api/notifications/{$otherNotification->uuid}/read")->assertNotFound();

        $this->postJson('/api/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('data.updated', 2);

        $this->getJson('/api/notifications/unread-count')->assertJsonPath('data.unread', 0);
        $this->assertSame(0, $otherNotification->fresh()->is_read);
    }

    public function test_notification_endpoints_require_login(): void
    {
        $this->getJson('/api/notifications')->assertUnauthorized();
        $this->postJson('/api/notifications/read-all')->assertUnauthorized();
    }
}
