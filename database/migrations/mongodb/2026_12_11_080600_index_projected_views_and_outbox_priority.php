<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $database = DB::connection('mongodb')->getDatabase();
        $database->view_markers->createIndex(['expires_at' => 1], ['expireAfterSeconds' => 0]);
        $database->nosql_outbox->createIndex(['pending' => 1, 'priority' => -1, 'due' => 1, '_id' => 1], [
            'name' => 'outbox_eligible_priority',
        ]);
    }

    public function down(): void
    {
        $database = DB::connection('mongodb')->getDatabase();
        $database->nosql_outbox->dropIndex('outbox_eligible_priority');
    }
};
