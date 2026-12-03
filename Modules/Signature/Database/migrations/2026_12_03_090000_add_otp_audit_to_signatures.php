<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('signatures', 'otp_audit')) {
            Schema::table('signatures', function (Blueprint $table) {
                $table->json('otp_audit')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('signatures', 'otp_audit')) {
            Schema::table('signatures', function (Blueprint $table) {
                $table->dropColumn('otp_audit');
            });
        }
    }
};
