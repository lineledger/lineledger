<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `Order-a` and `order-A` are two Idempotency-Keys. MySQL's usual collation
     * took them for one, so the second request was refused, or answered with
     * the first one's response. SQLite always told them apart.
     *
     * 255 characters of utf8mb4 still fit the unique index: 1,028 bytes with the
     * API key's id, of the 3,072 it may have.
     */
    public function up(): void
    {
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        RestartableSchema::table('api_idempotency_keys', function (Blueprint $table) {
            $table->string('key', 255)->collation('utf8mb4_bin')->change();
        });
    }

    /**
     * Left as it is: two keys that differ only by case could be there by now,
     * and the old collation would not take them both.
     */
    public function down(): void {}
};
