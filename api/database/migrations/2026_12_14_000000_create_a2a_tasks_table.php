<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A2A (Agent-to-Agent) booking tasks: one row per partner trip-quote request.
 *
 * Production has no database/migrations folder (only api/app is bind-mounted), so run this one file:
 *   docker cp api/database/migrations/2026_12_14_000000_create_a2a_tasks_table.php \
 *     future-limo-dispatch-application-1:/fleetbase/api/database/migrations/
 *   docker exec future-limo-dispatch-application-1 php artisan migrate --force \
 *     --path=database/migrations/2026_12_14_000000_create_a2a_tasks_table.php
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('a2a_tasks', function (Blueprint $table) {
            $table->uuid('id')->primary();              // A2A taskId
            $table->uuid('context_id')->nullable()->index();
            $table->string('caller_name', 100)->index(); // partner name from A2A_API_KEYS
            // submitted | working | input-required | completed | canceled | rejected | failed
            $table->string('status', 20)->default('submitted')->index();
            $table->string('fleetbase_order_uuid', 191)->nullable()->index();
            $table->json('request_payload');
            $table->text('status_message')->nullable();
            $table->integer('quoted_amount_cents')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('a2a_tasks');
    }
};
