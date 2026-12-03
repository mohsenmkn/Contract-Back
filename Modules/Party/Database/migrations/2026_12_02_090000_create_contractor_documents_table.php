<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contractor_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('party_id')->unique()->constrained('parties')->cascadeOnDelete();
            $table->string('signature_certificate_path')->nullable();
            $table->string('signature_image_path')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contractor_documents');
    }
};
