<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'account_status')) {
                $table->string('account_status', 20)->default('active')->index();
            }
            if (!Schema::hasColumn('users', 'suspended_at')) {
                $table->timestamp('suspended_at')->nullable();
            }
            if (!Schema::hasColumn('users', 'suspension_ends_at')) {
                $table->timestamp('suspension_ends_at')->nullable();
            }
            if (!Schema::hasColumn('users', 'suspension_reason')) {
                $table->text('suspension_reason')->nullable();
            }
            if (!Schema::hasColumn('users', 'banned_at')) {
                $table->timestamp('banned_at')->nullable();
            }
            if (!Schema::hasColumn('users', 'ban_reason')) {
                $table->text('ban_reason')->nullable();
            }
            if (!Schema::hasColumn('users', 'banned_by')) {
                $table->foreignId('banned_by')->nullable()->constrained('users')->nullOnDelete();
            }
        });

        DB::table('users')
            ->where('is_active', false)
            ->where('account_status', 'active')
            ->update(['account_status' => 'deactivated']);

        Schema::table('seller_profiles', function (Blueprint $table) {
            if (!Schema::hasColumn('seller_profiles', 'is_suspended')) {
                $table->boolean('is_suspended')->default(false)->index();
            }
            if (!Schema::hasColumn('seller_profiles', 'suspended_at')) {
                $table->timestamp('suspended_at')->nullable();
            }
            if (!Schema::hasColumn('seller_profiles', 'suspension_reason')) {
                $table->text('suspension_reason')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('seller_profiles', function (Blueprint $table) {
            if (Schema::hasColumn('seller_profiles', 'is_suspended')) {
                $table->dropIndex(['is_suspended']);
                $table->dropColumn(['is_suspended', 'suspended_at', 'suspension_reason']);
            }
        });

        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'banned_by')) {
                $table->dropConstrainedForeignId('banned_by');
            }

            $columns = [
                'account_status',
                'suspended_at',
                'suspension_ends_at',
                'suspension_reason',
                'banned_at',
                'ban_reason',
            ];
            foreach ($columns as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
