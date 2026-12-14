<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('resource_id', 40);
            $table->dateTime('slot_start');
            $table->string('customer_ref', 64);
            $table->string('status', 16);
            $table->dateTime('held_until');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });

        // One live row per slot, enforced by the database; SQLite and PostgreSQL support partial indexes, MySQL does not.
        DB::statement("CREATE UNIQUE INDEX reservations_one_live_slot ON reservations (resource_id, slot_start) WHERE status IN ('held', 'confirmed')");

        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->string('key', 64)->primary();
            $table->char('request_hash', 64);
            $table->json('response');
            $table->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
        Schema::dropIfExists('reservations');
    }
};
