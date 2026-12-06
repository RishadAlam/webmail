<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('device_hash', 64)->index();
            $table->text('endpoint');
            $table->char('endpoint_hash', 64);
            $table->string('public_key', 128);
            $table->text('auth_token');
            $table->string('content_encoding', 16);
            $table->unsignedInteger('auth_version');
            $table->string('label', 120);
            $table->unsignedTinyInteger('failures')->default(0);
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'endpoint_hash']);
            $table->index('endpoint_hash');
        });
        Schema::create('web_push_keys', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('public_key', 128);
            $table->text('private_key');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_push_keys');
        Schema::dropIfExists('push_subscriptions');
    }
};
