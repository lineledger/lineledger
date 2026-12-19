<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The row an API write locks for as long as it runs, so that an
        // organization's API writes take turns (OrganizationWriteLock). One per
        // organization, made by its first API write. None are made here: new and
        // restored organizations need that path anyway, and most never use the API.
        //
        // Nothing else may lock these rows, so no foreign key may point here: an
        // insert that refers to a row takes a shared lock on it. The key out to
        // companies costs that shared lock once, when the row is made.
        //
        // Holds no data: excluded from company backups (BackupTableRegistry).
        Schema::create('api_write_locks', function (Blueprint $table) {
            $table->foreignId('company_id')->primary()->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_write_locks');
    }
};
