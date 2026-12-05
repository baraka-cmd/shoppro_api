<?php

namespace Tests\Feature;

use App\Models\RefreshToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AuthSessionSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_is_rate_limited_by_account_and_ip(): void
    {
        $email = uniqid('rate-limit-', true) . '@shoppro.test';
        $statuses = [];
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $statuses[] = $this->postJson('/api/v1/auth/login', [
                'email' => $email,
                'password' => 'Incorrect-password',
            ])->status();
        }

        $this->assertSame([401, 401, 401, 401, 401, 429], $statuses);
    }

    public function test_password_reset_request_does_not_disclose_account_existence(): void
    {
        Notification::fake();
        $user = $this->createUser();

        $knownEmailResponse = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => $user->email,
        ]);
        $unknownEmailResponse = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'unknown-' . uniqid() . '@shoppro.test',
        ]);

        $knownEmailResponse->assertOk();
        $unknownEmailResponse->assertOk();
        $this->assertSame(
            $knownEmailResponse->json(),
            $unknownEmailResponse->json(),
        );
    }

    public function test_refresh_token_is_rotated_and_cannot_be_reused(): void
    {
        $user = $this->createUser();
        $refreshToken = $this->createRefreshToken($user);

        $this->postJson('/api/v1/auth/refresh-token', [
            'refresh_token' => $refreshToken->token,
        ])->assertOk()
            ->assertJsonPath('success', true);

        $this->assertTrue($refreshToken->fresh()->is_revoked);

        $this->postJson('/api/v1/auth/refresh-token', [
            'refresh_token' => $refreshToken->token,
        ])->assertUnauthorized();
    }

    public function test_access_tokens_expire_after_the_configured_lifetime(): void
    {
        $user = $this->createUser();
        $accessToken = $user->createToken('test-device');
        $accessToken->accessToken->forceFill([
        'created_at' => now()->subMinutes(config('sanctum.expiration') + 1),
        ])->save();

        $this->withToken($accessToken->plainTextToken)
        ->getJson('/api/v1/auth/profile')
        ->assertUnauthorized();
    }

    public function test_password_change_revokes_access_and_refresh_tokens(): void
    {
        $user = $this->createUser();
        $accessToken = $user->createToken('test-device');
        $refreshToken = $this->createRefreshToken($user);

        $this->withToken($accessToken->plainTextToken)
            ->postJson('/api/v1/auth/change-password', [
                'current_password' => 'Current-password1!',
                'new_password' => 'New-password2!',
                'new_password_confirmation' => 'New-password2!',
            ])
            ->assertOk();

        $this->assertDatabaseMissing('personal_access_tokens', [
            'id' => $accessToken->accessToken->id,
        ]);
        $this->assertTrue($refreshToken->fresh()->is_revoked);
    }

    public function test_logout_revokes_the_current_refresh_token(): void
    {
        $user = $this->createUser();
        $accessToken = $user->createToken('test-device');
        $refreshToken = $this->createRefreshToken($user);

        $this->withToken($accessToken->plainTextToken)
            ->postJson('/api/v1/auth/logout', [
                'refresh_token' => $refreshToken->token,
            ])
            ->assertOk();

        $this->assertTrue($refreshToken->fresh()->is_revoked);
        $this->assertDatabaseMissing('personal_access_tokens', [
            'id' => $accessToken->accessToken->id,
        ]);
    }

    public function test_logout_cannot_revoke_another_users_refresh_token(): void
    {
        $user = $this->createUser();
        $otherUser = $this->createUser();
        $accessToken = $user->createToken('test-device');
        $otherRefreshToken = $this->createRefreshToken($otherUser);

        $this->withToken($accessToken->plainTextToken)
            ->postJson('/api/v1/auth/logout', [
                'refresh_token' => $otherRefreshToken->token,
            ])
            ->assertOk();

        $this->assertFalse($otherRefreshToken->fresh()->is_revoked);
    }

    private function createUser(): User
    {
        return User::create([
            'name' => 'Security test user',
            'email' => uniqid('security-', true) . '@shoppro.test',
            'password' => Hash::make('Current-password1!'),
            'is_active' => true,
            'account_status' => 'active',
        ]);
    }

    private function createRefreshToken(User $user): RefreshToken
    {
        return RefreshToken::create([
            'user_id' => $user->id,
            'token' => RefreshToken::generateToken(),
            'expires_at' => now()->addDays(30),
            'is_active' => true,
        ]);
    }
}
