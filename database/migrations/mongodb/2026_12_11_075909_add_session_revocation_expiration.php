<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::connection('mongodb')->getDatabase()->auth_session_revocations
            ->createIndex(['expires_at' => 1], ['expireAfterSeconds' => 0]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Keep revocations so sessions rejected before rollback remain rejected.
    }
};
