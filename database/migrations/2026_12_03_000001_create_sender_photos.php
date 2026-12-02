<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sender_photos', function (Blueprint $table) {
            $table->string('key', 100)->primary();
            $table->string('mime', 40)->nullable();
            $table->mediumText('data')->nullable();
            $table->timestamp('checked_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sender_photos');
    }
};
