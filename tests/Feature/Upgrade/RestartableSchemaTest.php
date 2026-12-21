<?php

use App\Support\Database\RestartableSchema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The steps RestartableSchema leaves out because they are done. That every
 * migration goes on from where it stopped is RestartableMigrationsTest's part.
 */

beforeEach(function () {
    $this->suite = DB::getDefaultConnection();
    config(['database.connections.restartable_schema' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
    DB::setDefaultConnection('restartable_schema');

    RestartableSchema::create('parents', function (Blueprint $table) {
        $table->id();
        $table->string('name')->index();
        $table->string('code');
    });
    RestartableSchema::create('children', function (Blueprint $table) {
        $table->id();
        $table->foreignId('parent_id')->constrained()->cascadeOnDelete();
    });
    DB::table('parents')->insert(['id' => 1, 'name' => 'A', 'code' => 'a']);
    DB::table('children')->insert(['id' => 1, 'parent_id' => 1]);
});

afterEach(function () {
    DB::purge('restartable_schema');
    DB::setDefaultConnection($this->suite);
});

test('changing a table keeps the rows that refer to it, and foreign keys are checked again after', function () {
    RestartableSchema::table('parents', function (Blueprint $table) {
        $table->string('name')->nullable()->change();
    });

    expect(DB::table('children')->count())->toBe(1);

    DB::table('parents')->delete();

    expect(DB::table('children')->count())->toBe(0);
});

test('an index can be dropped and added again with other columns in one go', function () {
    $change = function (): void {
        RestartableSchema::table('parents', function (Blueprint $table) {
            $table->dropIndex('parents_name_index');
            $table->index(['name', 'code'], 'parents_name_index');
        });
    };

    $change();
    $change();

    expect(array_column(Schema::getIndexes('parents'), 'columns', 'name')['parents_name_index'])->toBe(['name', 'code']);
});

test('a table that has some of the columns gets the others', function () {
    Schema::table('parents', fn (Blueprint $table) => $table->string('city')->nullable());

    RestartableSchema::table('parents', function (Blueprint $table) {
        $table->string('city')->nullable();
        $table->string('postcode')->nullable()->unique();
    });

    expect(Schema::getColumnListing('parents'))->toBe(['id', 'name', 'code', 'city', 'postcode'])
        ->and(Schema::hasIndex('parents', ['postcode'], 'unique'))->toBeTrue();
});

test('it refuses a step it can\'t recognise as done', function () {
    RestartableSchema::table('parents', fn (Blueprint $table) => $table->renameColumn('name', 'title'));
})->throws(LogicException::class, 'renameColumn');
