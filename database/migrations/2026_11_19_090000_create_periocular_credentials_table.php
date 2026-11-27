<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stores only what the server needs to verify a periocular login: the public key
     * and the fuzzy extractor's helper data. No eye images, feature vectors, PIN or
     * private key ever reach the server.
     */
    public function up(): void
    {
        Schema::create('periocular_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('public_key', 130);
            $table->json('helper_data');
            $table->string('model_version', 64);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('periocular_credentials');
    }
};
