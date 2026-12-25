<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Content reporting and blocking (App Store Guideline 1.2): a user reports
 * another user (a chat message, a trip, a rating) and/or blocks them, so the
 * two are never matched or chat again. Admins can suspend a reported user.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('blocker_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('blocked_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['blocker_id', 'blocked_id']);
            $table->index('blocked_id');
        });

        Schema::create('user_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reporter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reported_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('context', 30);            // ride_chat | chat | ride | delivery | rating
            $table->string('context_id', 64)->nullable();
            $table->string('reason', 30);             // harassment | inappropriate | spam | safety | fraud | other
            $table->text('details')->nullable();
            $table->text('message_text')->nullable(); // the reported message, as the reporter saw it
            $table->string('status', 20)->default('open'); // open | actioned | dismissed
            $table->text('admin_note')->nullable();
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('suspended_at')->nullable();
            $table->string('suspension_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['suspended_at', 'suspension_reason']);
        });
        Schema::dropIfExists('user_reports');
        Schema::dropIfExists('user_blocks');
    }
};
