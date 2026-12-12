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
        $db = DB::connection('mongodb')->getDatabase();
        $db->products->createIndex(
            ['name' => 'text', 'description' => 'text', 'category.name' => 'text'],
            ['name' => 'catalog_vi_text', 'default_language' => 'none', 'weights' => ['name' => 8, 'category.name' => 2]],
        );
        $validator = ['$jsonSchema' => [
            'bsonType' => 'object',
            'required' => ['code', 'kind', 'value', 'active', 'used'],
            'properties' => [
                'code' => ['bsonType' => 'string', 'pattern' => '^[A-Z0-9_-]{1,50}$'],
                'kind' => ['enum' => ['FIXED', 'PERCENT', 'FREESHIP']],
                'value' => ['bsonType' => ['int', 'long'], 'minimum' => 0],
                'active' => ['bsonType' => 'bool'],
                'used' => ['bsonType' => ['int', 'long'], 'minimum' => 0],
            ],
        ]];
        $collections = $db->listCollectionNames(['filter' => ['name' => 'vouchers']]);
        if (iterator_to_array($collections) === []) {
            $db->createCollection('vouchers', ['validator' => $validator]);
        } else {
            $db->command(['collMod' => 'vouchers', 'validator' => $validator])->toArray();
        }
        $db->vouchers->createIndex(['code' => 1], ['unique' => true]);
        $db->voucher_customers->createIndex(['code' => 1, 'customer' => 1], ['unique' => true]);
        foreach (['HOATUOI2026' => ['FIXED', 50000], 'FREESHIP' => ['FREESHIP', 0]] as $code => [$kind, $value]) {
            $db->vouchers->updateOne(['code' => $code], ['$setOnInsert' => [
                'code' => $code, 'kind' => $kind, 'value' => $value, 'active' => true, 'used' => 0,
            ]], ['upsert' => true]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Vouchers and their usage are business records. Retain them during rollback.
    }
};
