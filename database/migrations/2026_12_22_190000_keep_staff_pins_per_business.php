<?php

use App\Services\StaffPinService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Moves staff PINs from users.pin_code, where they were readable and shared by all
 * businesses, to a keyed fingerprint per person and business. Everyone's PIN keeps working in
 * each business they belong to.
 *
 * Tills that are already registered stay paired and get their key at the next correct PIN.
 *
 * Back up the database first: the readable PINs are deleted and can't be worked out again.
 * MySQL can't undo half a migration, so each step can be run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (blank(config('app.key'))) {
            throw new RuntimeException('Set APP_KEY first (php artisan key:generate). Staff PINs are protected with it.');
        }

        if (! Schema::hasColumn('user__businesses', 'pin_hash')) {
            Schema::table('user__businesses', function (Blueprint $table) {
                $table->string('pin_hash', 64)->nullable()->after('is_active');
                $table->unique(['business_id', 'pin_hash'], 'user_businesses_pin_unique');
            });
        }

        if (! Schema::hasColumn('device_registrations', 'till_paired_at')) {
            Schema::table('device_registrations', function (Blueprint $table) {
                $table->string('till_key_hash', 64)->nullable()->after('status');
                $table->timestamp('till_paired_at')->nullable()->after('till_key_hash');
            });
            DB::table('device_registrations')->update(['till_paired_at' => now()]);
        }

        if (Schema::hasColumn('users', 'pin_code')) {
            $this->movePins();

            Schema::table('users', function (Blueprint $table) {
                $table->dropIndex(['pin_code']);
            });
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('pin_code');
            });
        }
    }

    /** Brings the old column back empty. The PINs have to be set again, or restored from a backup. */
    public function down(): void
    {
        if (! Schema::hasColumn('users', 'pin_code')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('pin_code', 6)->nullable()->after('password');
                $table->index('pin_code');
            });
        }

        // The unique index also serves the business_id foreign key, so MySQL needs the
        // original one in place, which it still is (business_id, user_id).
        Schema::table('user__businesses', function (Blueprint $table) {
            $table->dropUnique('user_businesses_pin_unique');
        });
        Schema::table('user__businesses', function (Blueprint $table) {
            $table->dropColumn('pin_hash');
        });
        Schema::table('device_registrations', function (Blueprint $table) {
            $table->dropColumn(['till_key_hash', 'till_paired_at']);
        });
    }

    private function movePins(): void
    {
        $key = (string) config('app.key');
        $memberships = DB::table('user__businesses')
            ->join('users', 'users.id', '=', 'user__businesses.user_id')
            ->whereNotNull('users.pin_code')
            ->where('users.pin_code', '!=', '')
            ->whereNull('user__businesses.pin_hash')
            // Two people were never meant to share a PIN. If they do, the first one keeps it,
            // because that is who the old sign-in picked.
            ->orderByDesc('user__businesses.is_active')
            ->orderBy('users.id')
            ->get(['user__businesses.id', 'user__businesses.business_id', 'users.id as user_id', 'users.pin_code']);

        $needNewPin = [];
        foreach ($memberships as $membership) {
            $hash = StaffPinService::fingerprint((int) $membership->business_id, (string) $membership->pin_code, $key);
            $taken = DB::table('user__businesses')
                ->where('business_id', $membership->business_id)
                ->where('pin_hash', $hash)
                ->exists();

            if ($taken) {
                $needNewPin[] = ['user_id' => $membership->user_id, 'business_id' => $membership->business_id];

                continue;
            }

            DB::table('user__businesses')->where('id', $membership->id)->update(['pin_hash' => $hash]);
        }

        if ($needNewPin !== []) {
            Log::warning('These people shared a PIN with a colleague and need a new one', $needNewPin);
        }
    }
};
