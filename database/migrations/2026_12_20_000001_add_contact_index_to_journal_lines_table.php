<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    /**
     * One customer's or vendor's balance on the A/R and A/P accounts is read
     * whenever an entry names them. Without this every line of those accounts is
     * read to find theirs: on 200,000 lines, 19 ms instead of under one.
     */
    public function up(): void
    {
        RestartableSchema::table('journal_lines', function (Blueprint $table) {
            $table->index(['contact_id', 'account_id'], 'journal_lines_contact_idx');
        });
    }

    public function down(): void
    {
        RestartableSchema::table('journal_lines', function (Blueprint $table) {
            $table->dropIndex('journal_lines_contact_idx');
        });
    }
};
