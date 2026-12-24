<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The row a write locks for as long as it runs, so that an organization's
        // writes take turns: the API's (OrganizationWriteLock) and the web app's
        // (OrganizationTurn). One per organization, made by its first write. None
        // are made here: new and restored organizations need that path anyway.
        //
        // Nothing else may lock these rows, so no foreign key may point here: an
        // insert that refers to a row takes a shared lock on it. The key out to
        // companies costs that shared lock once, when the row is made.
        //
        // Holds no data: excluded from company backups (BackupTableRegistry).
        RestartableSchema::create('api_write_locks', function (Blueprint $table) {
            $table->foreignId('company_id')->primary()->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_write_locks');
    }
};
