<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drafts', function (Blueprint $table) {
            $table->string('kind', 16)->default('message');
            $table->timestamp('send_at')->nullable()->index();
            $table->text('schedule_error')->nullable();
        });
        Schema::create('mailbox_vacations', function (Blueprint $table) {
            $table->foreignId('mailbox_id')->primary()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->string('subject', 200)->nullable();
            $table->text('body')->nullable();
            $table->boolean('contacts_only')->default(false);
            $table->string('timezone', 64)->default('UTC');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('vacation_replies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mailbox_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('message_id')->nullable()->constrained()->nullOnDelete();
            $table->string('sender_email', 254);
            $table->string('status', 16)->default('pending');
            $table->text('error')->nullable();
            $table->uuid('draft_id')->nullable();
            $table->timestamps();
            $table->index(['mailbox_id', 'sender_email', 'created_at']);
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vacation_replies');
        Schema::dropIfExists('mailbox_vacations');
        Schema::table('drafts', fn (Blueprint $table) => $table->dropColumn(['kind', 'send_at', 'schedule_error']));
    }
};
