<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! Schema::hasTable('bulletin_sends')) {
            return;
        }

        $engine = DB::table('information_schema.tables')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'bulletin_sends')
            ->value('ENGINE');

        if (strtolower((string) $engine) === 'innodb') {
            return;
        }

        $grammar = DB::connection()->getQueryGrammar();
        DB::statement('ALTER TABLE ' . $grammar->wrapTable('bulletin_sends') . ' ENGINE=InnoDB');
    }

    public function down(): void
    {
        // Converting back to a non-transactional engine is intentionally unsupported.
    }
};