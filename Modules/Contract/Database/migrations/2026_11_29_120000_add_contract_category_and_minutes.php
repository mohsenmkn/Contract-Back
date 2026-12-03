<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->string('contract_category', 20)->default('hourly')->after('type');
        });
        Schema::create('contract_minutes', function (Blueprint $table) {
            $table->id();
            $table->string('title', 255);
            $table->string('contract_category', 20);
            $table->longText('content');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('contract_category');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contract_minutes');
        Schema::table('contracts', fn (Blueprint $table) => $table->dropColumn('contract_category'));
    }
};
