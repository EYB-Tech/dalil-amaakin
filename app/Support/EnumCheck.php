<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * MySQL 8.0.16+ enforces CHECK constraints. These helpers add them, plus the generated "flag" columns that stand in
 * for partial unique indexes (MySQL has none), plus append-only triggers.
 */
final class EnumCheck
{
    /** @param class-string<\BackedEnum> $enum */
    public static function in(string $table, string $column, string $enum, bool $nullable = false): void
    {
        $list = implode(', ', array_map(fn (string $v) => "'".str_replace("'", "''", $v)."'", array_map(fn ($c) => $c->value, $enum::cases())));
        $null = $nullable ? " OR {$column} IS NULL" : '';
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_{$column}_check CHECK ({$column} IN ({$list}){$null})");
    }

    public static function check(string $table, string $name, string $expression): void
    {
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_{$name} CHECK ({$expression})");
    }

    public static function dropCheck(string $table, string $name): void
    {
        DB::statement("ALTER TABLE {$table} DROP CHECK {$table}_{$name}");
    }

    /**
     * A unique rule that only applies to some rows ("one approved claim per place"). The generated column is NULL for
     * rows outside the rule, and NULLs never collide in a unique index.
     */
    public static function uniqueWhere(string $table, string $indexName, string $keyExpression, string $when, string $type = 'varchar(191)'): void
    {
        $col = $indexName.'_key';
        DB::statement("ALTER TABLE {$table} ADD COLUMN {$col} {$type} GENERATED ALWAYS AS (CASE WHEN {$when} THEN {$keyExpression} END) VIRTUAL, ADD UNIQUE INDEX {$indexName} ({$col})");
    }

    public static function dropUniqueWhere(string $table, string $indexName): void
    {
        $col = $indexName.'_key';
        DB::statement("ALTER TABLE {$table} DROP INDEX {$indexName}");
        DB::statement("ALTER TABLE {$table} DROP COLUMN {$col}");
    }

    /**
     * Database-level append-only: UPDATE and DELETE raise an error. OPTIONAL hardening on top of the app-layer guard
     * (App\Models\Concerns\AppendOnly). Needs the TRIGGER privilege, and on a server with binary logging also SUPER or
     * log_bin_trust_function_creators=1. Returns false (never throws) when the host refuses. Idempotent.
     * MySQL does not fire triggers for TRUNCATE.
     */
    public static function tryAppendOnly(string $table): bool
    {
        try {
            foreach (['update', 'delete'] as $op) {
                $name = "{$table}_no_{$op}";
                DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
                DB::unprepared('CREATE TRIGGER '.$name.' BEFORE '.strtoupper($op)." ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} is append-only'");
            }
        } catch (QueryException $e) {
            self::dropAppendOnly($table);

            return false;
        }

        return true;
    }

    public static function dropAppendOnly(string $table): void
    {
        foreach (['update', 'delete'] as $op) {
            try {
                DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_{$op}");
            } catch (QueryException) {
            }
        }
    }
}
