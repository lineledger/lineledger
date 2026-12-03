<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A key with no creator was limited by its scopes alone, whether it was
     * made from the console that way or its creator had since deleted their
     * account. Only the first kind keeps that: it is marked here.
     */
    public function up(): void
    {
        Schema::table('company_api_keys', function (Blueprint $table) {
            $table->boolean('unattributed')->default(false)->after('created_by_user_id');
        });

        // A key the security log saw made in the app had a creator.
        $hadCreator = [];

        foreach (DB::table('security_logs')->whereIn('event', ['api_key_created', 'api_key_rotated'])->select('id', 'metadata')->lazyById() as $row) {
            $metadata = json_decode((string) $row->metadata, true);
            $id = is_array($metadata) ? ($metadata['new_api_key_id'] ?? $metadata['api_key_id'] ?? null) : null;

            if (is_int($id)) {
                $hadCreator[$id] = true;
            }
        }

        foreach (DB::table('company_api_keys')->whereNull('created_by_user_id')->pluck('id') as $id) {
            if (! isset($hadCreator[(int) $id])) {
                DB::table('company_api_keys')->where('id', $id)->update(['unattributed' => true]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('company_api_keys', function (Blueprint $table) {
            $table->dropColumn('unattributed');
        });
    }
};
