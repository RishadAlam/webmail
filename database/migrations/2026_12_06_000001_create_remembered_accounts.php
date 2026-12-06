<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('remembered_accounts', function (Blueprint $table) {
            $table->id();
            $table->char('device_hash', 64);
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('password_fingerprint', 64);
            $table->unsignedInteger('auth_version');
            $table->unsignedBigInteger('mfa_epoch')->nullable();
            $table->timestamp('last_used_at');
            $table->timestamp('expires_at')->index();
            $table->timestamps();
            $table->unique(['device_hash', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('remembered_accounts');
    }
};
