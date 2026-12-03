<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('parties', function (Blueprint $table) {
            $table->string('otp_code')->nullable();
            $table->timestamp('otp_expires_at')->nullable();
        });

        DB::table('users')->where('employee_type', 'contractor')->orderBy('id')->chunkById(100, function ($users) {
            foreach ($users as $user) {
                $party = !empty($user->party_id) ? DB::table('parties')->where('id', $user->party_id)->first() : null;
                if (!$party) {
                    $nationalId = !empty($user->national_code) && mb_strlen($user->national_code) <= 11
                        && !DB::table('parties')->where('national_id', $user->national_code)->exists()
                        ? $user->national_code : null;
                    $partyId = DB::table('parties')->insertGetId([
                        'name' => $user->name,
                        'national_id' => $nationalId,
                        'phone' => $user->mobile,
                        'email' => $user->email,
                        'type' => 'real',
                        'role' => 'contractor',
                        'is_active' => (bool) ($user->is_active ?? true),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                } else {
                    $partyId = $party->id;
                    $partyUpdate = [];
                    if (!empty($user->mobile)) $partyUpdate['phone'] = $user->mobile;
                    if (empty($party->email) && !empty($user->email)) $partyUpdate['email'] = $user->email;
                    if (empty($party->national_id) && !empty($user->national_code) && mb_strlen($user->national_code) <= 11
                        && !DB::table('parties')->where('national_id', $user->national_code)->where('id', '!=', $partyId)->exists()) $partyUpdate['national_id'] = $user->national_code;
                    if (!in_array($party->role, ['contractor', 'both'], true)) $partyUpdate['role'] = 'both';
                    if ($partyUpdate) DB::table('parties')->where('id', $partyId)->update($partyUpdate);
                }

                DB::table('parties')->where('id', $partyId)->update(['user_id' => null]);
                DB::table('personal_access_tokens')->where('tokenable_type', 'Modules\\Auth\\App\\Models\\User')->where('tokenable_id', $user->id)->delete();
                DB::table('model_has_roles')->where('model_type', 'Modules\\Auth\\App\\Models\\User')->where('model_id', $user->id)
                    ->whereIn('role_id', DB::table('roles')->where('name', 'contractor')->select('id'))->delete();
                DB::table('users')->where('id', $user->id)->update([
                    'name' => 'حساب پیمانکار منتقل‌شده ' . $user->id,
                    'mobile' => 'archived-' . $user->id,
                    'email' => null,
                    'national_code' => null,
                    'personnel_code' => null,
                    'password' => Hash::make(bin2hex(random_bytes(32))),
                    'party_id' => null,
                    'employee_type' => 'legacy_contractor',
                    'is_active' => false,
                    'updated_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('parties', function (Blueprint $table) {
            $table->dropColumn(['otp_code', 'otp_expires_at']);
        });
    }
};
