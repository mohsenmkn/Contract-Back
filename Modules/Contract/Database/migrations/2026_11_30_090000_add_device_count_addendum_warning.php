<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contract_items', function (Blueprint $table) {
            $table->unsignedInteger('device_count')->nullable()->after('quantity');
        });

        Schema::table('contracts', function (Blueprint $table) {
            $table->boolean('requires_device_count_addendum')->default(false)->after('current_amount');
            $table->text('device_count_warning')->nullable()->after('requires_device_count_addendum');
        });
    }

    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn(['requires_device_count_addendum', 'device_count_warning']);
        });

        Schema::table('contract_items', function (Blueprint $table) {
            $table->dropColumn('device_count');
        });
    }
};
