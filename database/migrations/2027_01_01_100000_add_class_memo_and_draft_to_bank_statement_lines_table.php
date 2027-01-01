<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    /**
     * What a person decides about an imported line before it is posted: the
     * class to track it under, the description to post in place of the bank's,
     * and that it was saved as a draft to finish later.
     */
    public function up(): void
    {
        RestartableSchema::table('bank_statement_lines', function (Blueprint $table) {
            $table->foreignId('suggested_class_id')->nullable()->after('suggested_contact_id')->constrained('classifications')->nullOnDelete();
            $table->text('memo')->nullable()->after('description');
            $table->timestamp('drafted_at')->nullable()->after('suggestion_source');
        });
    }

    public function down(): void
    {
        RestartableSchema::table('bank_statement_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('suggested_class_id');
            $table->dropColumn(['memo', 'drafted_at']);
        });
    }
};
