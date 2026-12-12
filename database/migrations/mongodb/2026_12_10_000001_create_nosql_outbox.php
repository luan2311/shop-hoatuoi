<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'mongodb';

    public function up(): void
    {
        $schema = Schema::connection('mongodb');
        if (! $schema->hasCollection('nosql_outbox')) {
            $schema->create('nosql_outbox');
        }
        $outbox = DB::connection('mongodb')->getDatabase()->nosql_outbox;
        $outbox->createIndex(['pending' => 1, 'due' => 1, '_id' => 1]);
        $outbox->createIndex(['kind' => 1, 'at' => 1]);
    }

    public function down(): void
    {
        throw new LogicException('Retain the durable NoSQL event history.');
    }
};
