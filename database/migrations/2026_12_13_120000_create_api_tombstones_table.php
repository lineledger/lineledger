<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per record the REST API exposed that has been deleted
        // (ApiTombstones), so a client syncing with updated_since can drop it:
        // GET /api/v1/deletions?since=. A contact deleted while it was both a
        // customer and a vendor leaves one row for each.
        //
        // Excluded from company backups (BackupTableRegistry): ids change on
        // restore, so a restored organization starts a fresh sync.
        RestartableSchema::create('api_tombstones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('resource', 40);
            $table->unsignedBigInteger('resource_id');
            $table->string('document_number')->nullable();
            $table->timestamp('deleted_at');

            $table->unique(['company_id', 'resource', 'resource_id']);
            $table->index(['company_id', 'deleted_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_tombstones');
    }
};
