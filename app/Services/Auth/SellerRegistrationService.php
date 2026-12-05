<?php

namespace App\Services\Auth;

use App\Models\RefreshToken;
use App\Models\Seller\SellerProfile;
use App\Models\User;
use App\Models\User\Role;
use App\Services\Admin\SellerKycService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class SellerRegistrationService
{
    public function __construct(private readonly SellerKycService $kycService)
    {
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, UploadedFile|null> $files
     * @return array{user: User, seller_profile: SellerProfile, token: string, refresh_token: string, expires_at: string}
     */
    public function register(array $data, array $files, ?string $ipAddress, ?string $userAgent): array
    {
        return DB::transaction(function () use ($data, $files, $ipAddress, $userAgent) {
            $nameParts = preg_split('/\s+/', trim($data['name']), 2) ?: [];
            $user = User::create([
                'name' => trim($data['name']),
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
            ]);

            $user->profile()->create([
                'first_name' => $nameParts[0] ?? null,
                'last_name' => $nameParts[1] ?? null,
                'phone' => $data['phone'],
                'country' => $data['country'],
                'city' => $data['city'],
                'address' => $data['address'] ?? null,
                'language' => 'fr',
                'currency' => 'FCFA',
            ]);

            $sellerRole = Role::query()
                ->where('name', 'seller')
                ->where('is_active', true)
                ->firstOrFail();
            $user->roles()->attach($sellerRole->id);

            $profile = SellerProfile::create([
                'user_id' => $user->id,
                'shop_name' => $data['shop_name'],
                'shop_slug' => SellerProfile::generateUniqueSlug($data['shop_name']),
                'shop_category' => $data['shop_category'],
                'seller_type' => $data['seller_type'],
                'description' => $data['description'],
                'phone' => $data['shop_phone'],
                'email' => $data['shop_email'] ?? null,
                'country' => $data['country'],
                'city' => $data['city'],
                'address' => $data['address'] ?? null,
                'kyc_status' => SellerProfile::KYC_PENDING,
                'terms_accepted_at' => now(),
                'seller_terms_accepted_at' => now(),
                'is_active' => true,
            ]);

            $token = $user->createAuthToken('auth_token');
            $refreshToken = RefreshToken::create([
                'user_id' => $user->id,
                'token' => RefreshToken::generateToken(),
                'device_name' => 'mobile',
                'device_type' => 'mobile',
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
                'expires_at' => now()->addDays(30),
                'is_active' => true,
            ]);

            if (($files['id_document'] ?? null) instanceof UploadedFile) {
                $this->kycService->submit($user, [
                    'id_type' => $data['id_type'],
                    'id_number' => $data['id_number'],
                ], $files);
            }

            $user->load('profile', 'roles.permissions');
            $profile->load('latestKycSubmission');

            return [
                'user' => $user,
                'seller_profile' => $profile,
                'token' => $token,
                'refresh_token' => $refreshToken->token,
                'expires_at' => $refreshToken->expires_at->toISOString(),
            ];
        });
    }
}
