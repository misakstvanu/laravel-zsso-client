<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Misakstvanu\ZssoClient\Support\LocalUserMerger;
use Misakstvanu\ZssoClient\Tests\Fixtures\User;

beforeEach(function () {
    // A pivot with a composite primary key, a table with an id and a unique
    // pair, a nullable owner, and an audit log with no foreign key at all.
    Schema::create('workspace_user', function (Blueprint $table) {
        $table->unsignedBigInteger('workspace_id');
        $table->foreignId('user_id')->constrained()->cascadeOnDelete();
        $table->string('role')->nullable();
        $table->primary(['workspace_id', 'user_id']);
    });

    Schema::create('votes', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('poll_id');
        $table->foreignId('user_id')->constrained()->cascadeOnDelete();
        $table->unique(['poll_id', 'user_id']);
    });

    Schema::create('tasks', function (Blueprint $table) {
        $table->id();
        $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
    });

    Schema::create('audit_log', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id')->nullable();
    });
});

function mergerUser(string $email): User
{
    return User::query()->create(['name' => $email, 'email' => $email, 'password' => 'x']);
}

test('every reference moves to the user that stays and the merged user is deleted', function () {
    $stays = mergerUser('stays@example.cz');
    $goes = mergerUser('goes@example.cz');

    DB::table('workspace_user')->insert(['workspace_id' => 1, 'user_id' => $goes->id, 'role' => 'admin']);
    DB::table('votes')->insert(['poll_id' => 7, 'user_id' => $goes->id]);
    DB::table('tasks')->insert(['assignee_id' => $goes->id]);
    DB::table('audit_log')->insert(['user_id' => $goes->id]);

    (new LocalUserMerger)->merge($goes, $stays, ['audit_log.user_id']);

    expect(User::query()->whereKey($goes->id)->exists())->toBeFalse()
        ->and(DB::table('workspace_user')->where('user_id', $stays->id)->value('role'))->toBe('admin')
        ->and(DB::table('votes')->where('user_id', $stays->id)->value('poll_id'))->toBe(7)
        ->and(DB::table('tasks')->value('assignee_id'))->toBe($stays->id)
        ->and(DB::table('audit_log')->value('user_id'))->toBe($stays->id);
});

test('a row that would duplicate one the user that stays has is dropped with the merged user', function () {
    $stays = mergerUser('stays@example.cz');
    $goes = mergerUser('goes@example.cz');

    DB::table('workspace_user')->insert([
        ['workspace_id' => 1, 'user_id' => $stays->id, 'role' => 'member'],
        ['workspace_id' => 1, 'user_id' => $goes->id, 'role' => 'admin'],
        ['workspace_id' => 2, 'user_id' => $goes->id, 'role' => 'admin'],
    ]);
    DB::table('votes')->insert([
        ['poll_id' => 7, 'user_id' => $stays->id],
        ['poll_id' => 7, 'user_id' => $goes->id],
    ]);

    (new LocalUserMerger)->merge($goes, $stays);

    expect(DB::table('workspace_user')->orderBy('workspace_id')->get(['workspace_id', 'user_id', 'role'])->map(fn ($row) => (array) $row)->all())
        ->toBe([
            ['workspace_id' => 1, 'user_id' => $stays->id, 'role' => 'member'],
            ['workspace_id' => 2, 'user_id' => $stays->id, 'role' => 'admin'],
        ])
        ->and(DB::table('votes')->count())->toBe(1);
});

test('a reference the app names that does not exist is skipped', function () {
    $stays = mergerUser('stays@example.cz');
    $goes = mergerUser('goes@example.cz');

    (new LocalUserMerger)->merge($goes, $stays, ['no_such_table.user_id', 'audit_log.no_such_column', 'nonsense']);

    expect(User::query()->count())->toBe(1);
});

test('a user cannot be merged into itself', function () {
    $user = mergerUser('same@example.cz');

    (new LocalUserMerger)->merge($user, $user);
})->throws(InvalidArgumentException::class);
