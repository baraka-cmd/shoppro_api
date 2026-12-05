<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin\AdminLog;
use App\Models\Seller\SellerProfile;
use App\Models\Support\Notification;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class AdminSellerController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'account_status' => ['nullable', 'in:active,deactivated,suspended,banned'],
            'kyc_status' => ['nullable', 'in:pending,verified,rejected'],
            'store_status' => ['nullable', 'in:active,inactive,suspended'],
            'featured' => ['nullable', 'boolean'],
            'sort_by' => ['nullable', Rule::in(['created_at', 'name', 'email'])],
            'sort_direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = User::query()
            ->whereHas('roles', fn (Builder $roles) => $roles->where('name', 'seller'))
            ->with(['profile', 'sellerProfile.latestKycSubmission'])
            ->withCount(['sellerProducts'])
            ->when($filters['search'] ?? null, function (Builder $query, string $search) {
                $query->where(function (Builder $query) use ($search) {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhereHas('profile', fn (Builder $profile) => $profile->where('phone', 'like', "%{$search}%"))
                        ->orWhereHas('sellerProfile', fn (Builder $profile) => $profile->where('shop_name', 'like', "%{$search}%"));
                });
            })
            ->when($filters['account_status'] ?? null, function (Builder $query, string $status) {
                if ($status === 'active') {
                    $query->where('is_active', true)->where('account_status', 'active');
                } elseif ($status === 'deactivated') {
                    $query->where('account_status', 'deactivated');
                } else {
                    $query->where('account_status', $status);
                }
            })
            ->when($filters['kyc_status'] ?? null, fn (Builder $query, string $status) =>
                $query->whereHas('sellerProfile', fn (Builder $profile) => $profile->where('kyc_status', $status))
            )
            ->when($filters['store_status'] ?? null, function (Builder $query, string $status) {
                $query->whereHas('sellerProfile', function (Builder $profile) use ($status) {
                    if ($status === 'active') {
                        $profile->where('is_active', true)->where('is_suspended', false);
                    } elseif ($status === 'suspended') {
                        $profile->where('is_suspended', true);
                    } else {
                        $profile->where('is_active', false)->where('is_suspended', false);
                    }
                });
            })
            ->when(array_key_exists('featured', $filters), fn (Builder $query) =>
                $query->whereHas('sellerProfile', fn (Builder $profile) => $profile->where('is_featured', $filters['featured']))
            );

        $sortBy = $filters['sort_by'] ?? 'created_at';
        $direction = $filters['sort_direction'] ?? 'desc';
        $sellers = $query->orderBy($sortBy, $direction)->paginate(
            $filters['per_page'] ?? 20,
            ['*'],
            'page',
            $filters['page'] ?? 1
        );

        return response()->json([
            'success' => true,
            'data' => collect($sellers->items())->map(fn (User $seller) => $this->formatSeller($seller)),
            'pagination' => [
                'total' => $sellers->total(),
                'count' => $sellers->count(),
                'per_page' => $sellers->perPage(),
                'current_page' => $sellers->currentPage(),
                'last_page' => $sellers->lastPage(),
                'has_more' => $sellers->hasMorePages(),
            ],
        ]);
    }

    public function stats()
    {
        $sellers = User::query()
            ->whereHas('roles', fn (Builder $roles) => $roles->where('name', 'seller'));

        return response()->json([
            'success' => true,
            'data' => [
                'total' => (clone $sellers)->count(),
                'active_accounts' => (clone $sellers)->where('is_active', true)->where('account_status', 'active')->count(),
                'suspended_accounts' => (clone $sellers)->where('account_status', 'suspended')->count(),
                'banned_accounts' => (clone $sellers)->where('account_status', 'banned')->count(),
                'kyc_pending' => SellerProfile::where('kyc_status', 'pending')->count(),
                'kyc_verified' => SellerProfile::where('kyc_status', 'verified')->count(),
                'kyc_rejected' => SellerProfile::where('kyc_status', 'rejected')->count(),
                'active_stores' => SellerProfile::where('is_active', true)->where('is_suspended', false)->count(),
                'suspended_stores' => SellerProfile::where('is_suspended', true)->count(),
                'featured_stores' => SellerProfile::where('is_featured', true)->count(),
            ],
        ]);
    }

    public function show(int $id)
    {
        $seller = $this->sellerQuery()->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $this->formatSeller($seller, true),
        ]);
    }

    public function update(int $id, Request $request)
    {
        $seller = $this->sellerQuery()->findOrFail($id);
        $profile = $seller->sellerProfile;
        abort_unless($profile, 404, 'Profil boutique introuvable.');

        $data = $request->validate([
            'shop_name' => ['sometimes', 'required', 'string', 'min:3', 'max:150', Rule::unique('seller_profiles', 'shop_name')->ignore($profile->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'country' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $old = $profile->only(array_keys($data));
        if (isset($data['shop_name']) && $data['shop_name'] !== $profile->shop_name) {
            $data['shop_slug'] = $this->generateUniqueSlug($data['shop_name'], $profile->id);
        }

        DB::transaction(function () use ($profile, $data, $old, $seller) {
            $profile->update($data);
            $this->audit($seller->id, 'update_store', 'sellers', SellerProfile::class, $profile->id, $old, $profile->only(array_keys($old)));
        });

        return response()->json([
            'success' => true,
            'message' => 'Boutique mise à jour.',
            'data' => $this->formatSeller($this->sellerQuery()->findOrFail($seller->id), true),
        ]);
    }

    public function activate(int $id)
    {
        return $this->setStoreFlag($id, 'is_active', true, 'activate_store');
    }

    public function deactivate(int $id)
    {
        return $this->setStoreFlag($id, 'is_active', false, 'deactivate_store');
    }

    public function suspend(int $id, Request $request)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);
        $seller = $this->sellerQuery()->findOrFail($id);
        $profile = $seller->sellerProfile;
        abort_unless($profile, 404, 'Profil boutique introuvable.');
        if ($profile->is_suspended) {
            throw new ConflictHttpException('Cette boutique est déjà suspendue.');
        }

        DB::transaction(function () use ($seller, $profile, $data) {
            $old = ['is_suspended' => $profile->is_suspended, 'suspension_reason' => $profile->suspension_reason];
            $profile->update([
                'is_suspended' => true,
                'suspended_at' => now(),
                'suspension_reason' => trim($data['reason']),
            ]);
            $this->audit($seller->id, 'suspend_store', 'sellers', SellerProfile::class, $profile->id, $old, [
                'is_suspended' => true,
                'reason' => trim($data['reason']),
            ]);
            $this->notifySeller($seller, 'Boutique suspendue', 'Votre boutique est temporairement suspendue. Motif : ' . trim($data['reason']));
        });

        return $this->actionResponse($seller->id, 'Boutique suspendue.');
    }

    public function unsuspend(int $id, Request $request)
    {
        $seller = $this->sellerQuery()->findOrFail($id);
        $profile = $seller->sellerProfile;
        abort_unless($profile, 404, 'Profil boutique introuvable.');
        if (!$profile->is_suspended) {
            throw new ConflictHttpException('Cette boutique n’est pas suspendue.');
        }

        DB::transaction(function () use ($seller, $profile, $request) {
            $old = ['is_suspended' => true, 'suspension_reason' => $profile->suspension_reason];
            $profile->update([
                'is_suspended' => false,
                'suspended_at' => null,
                'suspension_reason' => null,
            ]);
            $this->audit($seller->id, 'unsuspend_store', 'sellers', SellerProfile::class, $profile->id, $old, [
                'is_suspended' => false,
            ]);
            $this->notifySeller($seller, 'Suspension levée', 'La suspension de votre boutique a été levée.');
        });

        return $this->actionResponse($seller->id, 'Suspension levée.');
    }

    public function feature(int $id, Request $request)
    {
        $data = $request->validate(['is_featured' => ['required', 'boolean']]);
        $seller = $this->sellerQuery()->findOrFail($id);
        $profile = $seller->sellerProfile;
        abort_unless($profile, 404, 'Profil boutique introuvable.');

        if ($data['is_featured'] && (
            !$profile->canPublishProducts()
            || !$seller->canAccessApplication()
        )) {
            throw new ConflictHttpException('Une boutique non publiable ne peut pas être mise en avant.');
        }

        DB::transaction(function () use ($profile, $data, $request) {
            $old = ['is_featured' => (bool) $profile->is_featured];
            $profile->update(['is_featured' => $data['is_featured']]);
            $this->audit($request->user()->id, 'feature_store', 'sellers', SellerProfile::class, $profile->id, $old, [
                'is_featured' => (bool) $profile->is_featured,
            ]);
        });

        return $this->actionResponse($seller->id, 'Visibilité de la boutique mise à jour.');
    }

    public function history(int $id)
    {
        $seller = $this->sellerQuery()->findOrFail($id);
        $profileId = $seller->sellerProfile?->id;

        $history = AdminLog::query()
            ->with('user:id,name,email')
            ->where('module', 'sellers')
            ->where(function ($query) use ($seller, $profileId) {
                $query->where('target_id', (string) $seller->id);
                if ($profileId) {
                    $query->orWhere('target_id', (string) $profileId);
                }
            })
            ->latest()
            ->paginate(30);

        return response()->json([
            'success' => true,
            'data' => collect($history->items())->map(fn (AdminLog $log) => [
                'id' => $log->id,
                'action' => $log->action,
                'description' => $log->description,
                'old_data' => $log->old_data,
                'new_data' => $log->new_data,
                'actor' => $log->user ? [
                    'id' => $log->user->id,
                    'name' => $log->user->name,
                    'email' => $log->user->email,
                ] : null,
                'created_at' => $log->created_at?->toIso8601String(),
            ]),
            'pagination' => [
                'total' => $history->total(),
                'current_page' => $history->currentPage(),
                'last_page' => $history->lastPage(),
            ],
        ]);
    }

    private function setStoreFlag(int $id, string $flag, bool $value, string $action)
    {
        $seller = $this->sellerQuery()->findOrFail($id);
        $profile = $seller->sellerProfile;
        abort_unless($profile, 404, 'Profil boutique introuvable.');

        $old = [$flag => (bool) $profile->{$flag}];
        $profile->update([$flag => $value]);
        $this->audit(request()->user()->id, $action, 'sellers', SellerProfile::class, $profile->id, $old, [$flag => $value]);

        return $this->actionResponse(
            $seller->id,
            $value ? 'Boutique activée.' : 'Boutique désactivée.'
        );
    }

    private function actionResponse(int $sellerId, string $message)
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $this->formatSeller($this->sellerQuery()->findOrFail($sellerId), true),
        ]);
    }

    private function sellerQuery(): Builder
    {
        return User::query()
            ->whereHas('roles', fn (Builder $roles) => $roles->where('name', 'seller'))
            ->with(['profile', 'sellerProfile.latestKycSubmission'])
            ->withCount('sellerProducts');
    }

    private function formatSeller(User $seller, bool $detailed = false): array
    {
        $profile = $seller->sellerProfile;
        $data = [
            'id' => $seller->id,
            'name' => $seller->name,
            'email' => $seller->email,
            'phone' => $seller->profile?->phone,
            'avatar' => $seller->profile?->avatar
                ? asset('storage/' . $seller->profile->avatar)
                : null,
            'account_status' => $seller->account_status ?? ($seller->is_active ? 'active' : 'deactivated'),
            'is_active' => (bool) $seller->is_active,
            'created_at' => $seller->created_at?->toIso8601String(),
            'store' => $profile ? [
                'id' => $profile->id,
                'name' => $profile->shop_name,
                'slug' => $profile->shop_slug,
                'description' => $profile->description,
                'logo_url' => $profile->logo_url,
                'banner_url' => $profile->banner_url,
                'email' => $profile->email,
                'phone' => $profile->phone,
                'address' => $profile->address,
                'city' => $profile->city,
                'country' => $profile->country,
                'is_active' => (bool) $profile->is_active,
                'is_suspended' => (bool) $profile->is_suspended,
                'suspended_at' => $profile->suspended_at?->toIso8601String(),
                'suspension_reason' => $profile->suspension_reason,
                'is_featured' => (bool) $profile->is_featured,
                'is_verified' => (bool) $profile->is_verified,
                'is_publicly_visible' => $profile->canPublishProducts() && $seller->canAccessApplication(),
            ] : null,
            'kyc' => $profile ? [
                'status' => $profile->kyc_status,
                'submission_status' => $profile->latestKycSubmission?->status,
                'reference' => $profile->latestKycSubmission?->reference,
                'verified_at' => $profile->kyc_verified_at?->toIso8601String(),
                'rejection_reason' => $profile->kyc_rejection_reason,
            ] : null,
            'products_count' => (int) ($seller->seller_products_count ?? 0),
            'orders_count' => (int) ($profile?->orders_count ?? 0),
            'reviews_count' => (int) ($profile?->reviews_count ?? 0),
            'average_rating' => (float) ($profile?->average_rating ?? 0),
        ];

        if ($detailed && $profile) {
            $data['commercial_activity'] = [
                'sales_count' => (int) $profile->sales_count,
            ];
            $actor = request()->user();
            if ($actor->isAdmin() || $actor->hasPermission('admin.sellers.finance')) {
                $data['finances'] = [
                    'commission_rate' => (float) $profile->commission_rate,
                    'available_balance' => (float) $profile->balance,
                    'pending_balance' => (float) $profile->pending_balance,
                    'total_revenue' => (float) $profile->total_revenue,
                    'payout_method' => $profile->payout_method,
                    'payout_account_masked' => $this->maskAccount($profile->payout_account),
                ];
            }
        }

        return $data;
    }

    private function audit(
        int $actorId,
        string $action,
        string $module,
        string $targetType,
        int $targetId,
        array $oldData,
        array $newData
    ): void {
        AdminLog::create([
            'user_id' => $actorId,
            'action' => $action,
            'module' => $module,
            'description' => 'Action administrative sur un vendeur ou sa boutique.',
            'target_type' => $targetType,
            'target_id' => (string) $targetId,
            'old_data' => $oldData,
            'new_data' => $newData,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'url' => request()->fullUrl(),
            'method' => request()->method(),
            'is_successful' => true,
        ]);
    }

    private function notifySeller(User $seller, string $title, string $body): void
    {
        Notification::create([
            'user_id' => $seller->id,
            'title' => $title,
            'body' => $body,
            'type' => 'system',
            'target_type' => 'seller_profile',
            'target_id' => (string) $seller->sellerProfile?->id,
            'is_read' => false,
            'received_at' => now(),
            'is_active' => true,
        ]);
    }

    private function maskAccount(?string $account): ?string
    {
        if (!$account) {
            return null;
        }

        if (str_contains($account, '@')) {
            [$local, $domain] = explode('@', $account, 2);
            return substr($local, 0, 2) . str_repeat('*', max(1, strlen($local) - 2)) . '@' . $domain;
        }

        return str_repeat('*', max(0, strlen($account) - 4)) . substr($account, -4);
    }

    private function generateUniqueSlug(string $name, int $profileId): string
    {
        $base = Str::slug($name) ?: 'boutique';
        $slug = $base;
        $suffix = 2;

        while (SellerProfile::withTrashed()
            ->where('shop_slug', $slug)
            ->where('id', '!=', $profileId)
            ->exists()) {
            $slug = "{$base}-{$suffix}";
            $suffix++;
        }

        return $slug;
    }
}
