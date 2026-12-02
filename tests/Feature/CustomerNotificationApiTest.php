<?php

namespace Tests\Feature;

use App\Models\Support\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerNotificationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_customers_can_only_list_and_remove_their_own_notifications(): void
    {
        $customer = $this->createUser('notification-owner@shoppro.test');
        $otherCustomer = $this->createUser('other-notification-owner@shoppro.test');
        $ownNotification = $this->createNotification($customer);
        $otherNotification = $this->createNotification($otherCustomer);

        $this->actingAs($customer)
            ->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ownNotification->id);

        $this->actingAs($customer)
            ->deleteJson("/api/v1/notifications/{$otherNotification->id}")
            ->assertNotFound();

        $this->assertTrue($otherNotification->fresh()->is_active);
    }

    private function createUser(string $email): User
    {
        return User::create([
            'name' => 'Customer',
            'email' => $email,
            'password' => 'password123',
            'is_active' => true,
        ]);
    }

    private function createNotification(User $user): Notification
    {
        return Notification::create([
            'user_id' => $user->id,
            'title' => 'Mise à jour de commande',
            'body' => 'Un colis a été expédié.',
            'type' => 'order',
            'target_type' => 'order',
            'target_id' => '1',
            'received_at' => now(),
            'is_active' => true,
        ]);
    }
}
