<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false);
        });

        Schema::create('generations', function (Blueprint $table) {
            // The id doubles as the Idempotency-Key sent to Pixelforge and as
            // metadata.local_id, so webhooks can be matched to this row even
            // when they arrive before the create request has returned.
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider_id')->nullable()->unique();
            $table->string('status', 20)->index();

            $table->text('prompt');
            $table->string('size', 20);
            $table->string('quality', 10);
            $table->json('reference_images');

            // All money columns are whole nanodollars (see App\Billing\Money).
            $table->unsignedBigInteger('estimated_charge');
            // Reserved against the user's balance until the generation finishes.
            $table->unsignedBigInteger('maximum_charge');
            $table->unsignedBigInteger('provider_cost')->nullable();
            $table->unsignedBigInteger('charge')->nullable();

            // Rates are fixed by Pixelforge when the generation is created.
            $table->json('rates')->nullable();
            $table->json('usage')->nullable();

            $table->text('image_url')->nullable();
            $table->timestamp('image_url_expires_at')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();

            $table->timestamp('completed_at')->nullable()->index();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });

        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 30);
            // Signed nanodollars: credits are positive, charges negative.
            $table->bigInteger('amount');
            $table->foreignUuid('generation_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamps();

            // The database itself refuses a second charge for the same generation.
            $table->unique(['generation_id', 'type']);
            $table->index('user_id');
        });

        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            // Pixelforge delivers at least once; the unique index is what makes handling idempotent.
            $table->string('event_id')->unique();
            $table->string('type');
            $table->string('provider_generation_id')->nullable();
            $table->json('payload');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('generations');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_admin');
        });
    }
};
