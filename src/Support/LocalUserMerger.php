<?php

namespace Misakstvanu\ZssoClient\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use InvalidArgumentException;

/**
 * Folds one local user into another: every row that points at the user being
 * merged away is moved to the one that stays, and the merged row is deleted.
 *
 * An app needs it when zSSO hands a linked user an e-mail address that a
 * second, never-linked row of this app already holds (an account an admin
 * created and nobody has signed in to yet). The address can only belong to
 * one row, and both rows are the same person, so they become one.
 *
 * Which rows point at a user is read from the schema: every foreign key that
 * references the users table, plus the `table.column` pairs an app passes for
 * references it keeps without a foreign key (audit logs and the like). Where a
 * unique index would turn the move into a duplicate (the user that stays is
 * already in that workspace, on that activity, …) the merged user's row is
 * left out of the move and then treated the way the foreign key's own
 * `ON DELETE` says: deleted under `CASCADE`, its reference cleared under
 * `SET NULL`, otherwise left for the database to judge. That is done here
 * rather than left to the database, which may not enforce foreign keys (an
 * SQLite test database).
 */
class LocalUserMerger
{
    /**
     * @param  list<string>  $extraReferences  `table.column` pairs that hold a
     *                                         user's key without a foreign key
     */
    public function merge(Model $from, Model $into, array $extraReferences = []): void
    {
        if (! $from->exists || ! $into->exists || $from->is($into)) {
            throw new InvalidArgumentException('Only two different, saved users can be merged.');
        }

        $connection = $into->getConnection();

        $connection->transaction(function () use ($connection, $from, $into, $extraReferences): void {
            $schema = $connection->getSchemaBuilder();

            foreach ($this->references($schema, $into->getTable(), $into->getKeyName(), $extraReferences) as [$table, $column, $onDelete]) {
                $this->move($connection, $schema, $table, $column, $from->getKey(), $into->getKey());
                $this->dropLeftovers($connection, $table, $column, $from->getKey(), $onDelete);
            }

            in_array(SoftDeletes::class, class_uses_recursive($from), true)
                ? $from->forceDelete()
                : $from->delete();
        });
    }

    /**
     * Every `[table, column, on delete]` that holds a key of the users table;
     * the action is null for a reference without a foreign key.
     *
     * @param  list<string>  $extraReferences
     * @return list<array{0: string, 1: string, 2: string|null}>
     */
    protected function references(SchemaBuilder $schema, string $usersTable, string $usersKey, array $extraReferences): array
    {
        $references = [];

        foreach ($schema->getTableListing($schema->getCurrentSchemaListing(), schemaQualified: false) as $table) {
            foreach ($schema->getForeignKeys($table) as $foreignKey) {
                if ($foreignKey['foreign_table'] !== $usersTable
                    || $foreignKey['foreign_columns'] !== [$usersKey]
                    || count($foreignKey['columns']) !== 1) {
                    continue;
                }

                $references[$table.'.'.$foreignKey['columns'][0]] = [$table, $foreignKey['columns'][0], strtolower((string) $foreignKey['on_delete'])];
            }
        }

        foreach ($extraReferences as $reference) {
            [$table, $column] = explode('.', $reference, 2) + [1 => null];

            if ($column !== null && ! isset($references[$reference]) && $schema->hasColumn($table, $column)) {
                $references[$reference] = [$table, $column, null];
            }
        }

        return array_values($references);
    }

    /**
     * Point the column's rows at the user that stays. A table without a
     * unique index over the column takes one update; otherwise each row is
     * moved only when the user that stays has no row it would collide with.
     */
    protected function move(ConnectionInterface $connection, SchemaBuilder $schema, string $table, string $column, mixed $from, mixed $into): void
    {
        $indexes = array_values(array_filter(
            $schema->getIndexes($table),
            fn (array $index): bool => ($index['unique'] || $index['primary']) && in_array($column, $index['columns'], true),
        ));

        if ($indexes === []) {
            $connection->table($table)->where($column, $from)->update([$column => $into]);

            return;
        }

        $identity = $this->identity($schema->getIndexes($table), $indexes);

        foreach ($connection->table($table)->where($column, $from)->get() as $row) {
            $row = (array) $row;

            if ($this->collides($connection, $table, $column, $into, $row, $indexes)) {
                continue;
            }

            $query = $connection->table($table);

            foreach ($identity as $key) {
                $query->where($key, $row[$key]);
            }

            $query->update([$column => $into]);
        }
    }

    /**
     * The rows the move had to leave on the merged user, handled as the
     * foreign key would handle them once that user is deleted.
     */
    protected function dropLeftovers(ConnectionInterface $connection, string $table, string $column, mixed $from, ?string $onDelete): void
    {
        match ($onDelete) {
            'cascade' => $connection->table($table)->where($column, $from)->delete(),
            'set null' => $connection->table($table)->where($column, $from)->update([$column => null]),
            default => null,
        };
    }

    /**
     * The columns that single out one row: the primary key, or else the first
     * unique index over the column.
     *
     * @param  list<array{columns: list<string>, primary: bool}>  $allIndexes
     * @param  list<array{columns: list<string>}>  $uniqueIndexes
     * @return list<string>
     */
    protected function identity(array $allIndexes, array $uniqueIndexes): array
    {
        foreach ($allIndexes as $index) {
            if ($index['primary']) {
                return $index['columns'];
            }
        }

        return $uniqueIndexes[0]['columns'];
    }

    /**
     * Whether moving the row would duplicate one the user that stays already
     * has under any of the unique indexes. A null in an indexed column never
     * collides, as in SQL itself.
     *
     * @param  array<string, mixed>  $row
     * @param  list<array{columns: list<string>}>  $indexes
     */
    protected function collides(ConnectionInterface $connection, string $table, string $column, mixed $into, array $row, array $indexes): bool
    {
        foreach ($indexes as $index) {
            $query = $connection->table($table)->where($column, $into);
            $nullable = false;

            foreach ($index['columns'] as $key) {
                if ($key === $column) {
                    continue;
                }

                if ($row[$key] === null) {
                    $nullable = true;

                    break;
                }

                $query->where($key, $row[$key]);
            }

            if (! $nullable && $query->exists()) {
                return true;
            }
        }

        return false;
    }
}
