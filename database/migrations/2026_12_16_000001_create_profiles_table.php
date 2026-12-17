<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('profiles', function (Blueprint $table) {
            $table->id();
            $table->string('username')->unique();
            // The customer account the profile belongs to. Used to stop one busy account starving the others.
            $table->string('account')->default('default')->index();
            $table->unsignedBigInteger('onlyfans_id')->nullable();
            $table->string('name')->nullable();

            // Last good data. likes stays null until a valid value is seen: null means "unknown", never 0.
            $table->unsignedBigInteger('likes')->nullable();
            $table->unsignedBigInteger('revision')->nullable();
            $table->json('raw_payload')->nullable();

            // When the stored data was last confirmed by a valid response.
            $table->timestamp('last_synced_at')->nullable();
            // When we last tried, whatever the result.
            $table->timestamp('last_attempted_at')->nullable();
            $table->string('last_outcome')->nullable();
            $table->text('last_error')->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestamp('next_refresh_at')->nullable()->index();

            $table->timestamps();
        });

        Schema::create('profile_refresh_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained()->cascadeOnDelete();
            $table->string('account')->index();
            $table->string('handler', 16);                    // fixed | legacy
            $table->string('outcome')->index();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedBigInteger('response_revision')->nullable();
            $table->unsignedBigInteger('response_likes')->nullable();
            $table->unsignedBigInteger('stored_likes')->nullable();   // likes in the DB after this attempt
            $table->unsignedBigInteger('stored_revision')->nullable();
            $table->unsignedInteger('attempt')->default(1);
            $table->unsignedInteger('queue_wait_ms')->nullable();     // time from dispatch to start
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('run_id')->nullable()->index();            // groups one workload run
            $table->text('message')->nullable();
            $table->timestamp('created_at', 3)->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profile_refresh_logs');
        Schema::dropIfExists('profiles');
    }
};
