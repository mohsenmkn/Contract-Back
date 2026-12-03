<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('signatures', function (Blueprint $table) {
            $table->foreignId('signer_party_id')->nullable()->after('signer_id')->constrained('parties')->nullOnDelete();
            $table->index('signer_party_id');
        });
        Schema::table('signatures', fn (Blueprint $table) => $table->unsignedBigInteger('signer_id')->nullable()->change());
    }

    public function down(): void
    {
        Schema::table('signatures', function (Blueprint $table) {
            $table->dropForeign(['signer_party_id']);
            $table->dropIndex(['signer_party_id']);
            $table->dropColumn('signer_party_id');
        });
    }
};
