<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_revocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('client_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['user_id', 'id']);
        });
        Schema::create('mcp_token_generations', function (Blueprint $table) {
            $table->string('token_id', 100)->primary();
            $table->unsignedBigInteger('generation');
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_token_generations');
        Schema::dropIfExists('mcp_revocations');
    }
};
