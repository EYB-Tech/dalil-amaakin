<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Adds CHECK constraints so the database itself rejects values the app enums do not know.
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

    /** Make a table append-only: UPDATE, DELETE and TRUNCATE raise an error. */
    public static function appendOnly(string $table): void
    {
        $fn = "{$table}_append_only";
        DB::unprepared("
            CREATE OR REPLACE FUNCTION {$fn}() RETURNS trigger AS \$\$
            BEGIN
                RAISE EXCEPTION '{$table} is append-only' USING ERRCODE = 'restrict_violation';
            END;
            \$\$ LANGUAGE plpgsql;
            CREATE TRIGGER {$table}_no_update_delete BEFORE UPDATE OR DELETE ON {$table}
                FOR EACH ROW EXECUTE FUNCTION {$fn}();
            CREATE TRIGGER {$table}_no_truncate BEFORE TRUNCATE ON {$table}
                FOR EACH STATEMENT EXECUTE FUNCTION {$fn}();
        ");
    }
}
