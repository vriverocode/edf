<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * FKs que apuntan (o salen) de las tablas renombradas.
     * La clave `table` está siempre en la nomenclatura vieja.
     */
    private array $foreignKeys = [
        ['table' => 'airbnb_rents', 'oldCol' => 'departament_id', 'newCol' => 'unit_id', 'oldRef' => 'departaments', 'newRef' => 'units', 'oldName' => 'airbnb_rents_departament_id_foreign', 'newName' => 'airbnb_rents_unit_id_foreign', 'onDelete' => 'cascade'],
        ['table' => 'bookings', 'oldCol' => 'departament_id', 'newCol' => 'unit_id', 'oldRef' => 'departaments', 'newRef' => 'units', 'oldName' => 'bookings_departament_id_foreign', 'newName' => 'bookings_unit_id_foreign', 'onDelete' => 'set null'],
        ['table' => 'credit_balances', 'oldCol' => 'departament_id', 'newCol' => 'unit_id', 'oldRef' => 'departaments', 'newRef' => 'units', 'oldName' => 'credit_balances_departament_id_foreign', 'newName' => 'credit_balances_unit_id_foreign', 'onDelete' => 'cascade'],
        ['table' => 'credit_transactions', 'oldCol' => 'departament_id', 'newCol' => 'unit_id', 'oldRef' => 'departaments', 'newRef' => 'units', 'oldName' => 'credit_transactions_departament_id_foreign', 'newName' => 'credit_transactions_unit_id_foreign', 'onDelete' => 'cascade'],
        ['table' => 'department_charges', 'oldCol' => 'departament_id', 'newCol' => 'unit_id', 'oldRef' => 'departaments', 'newRef' => 'units', 'oldName' => 'department_charges_departament_id_foreign', 'newName' => 'unit_charges_unit_id_foreign', 'onDelete' => 'cascade'],
        ['table' => 'expenses', 'oldCol' => 'departament_id', 'newCol' => 'unit_id', 'oldRef' => 'departaments', 'newRef' => 'units', 'oldName' => 'expenses_departament_id_foreign', 'newName' => 'expenses_unit_id_foreign', 'onDelete' => 'set null'],
        ['table' => 'multas', 'oldCol' => 'departament_id', 'newCol' => 'unit_id', 'oldRef' => 'departaments', 'newRef' => 'units', 'oldName' => 'multas_departament_id_foreign', 'newName' => 'multas_unit_id_foreign', 'onDelete' => 'cascade'],
        ['table' => 'peoples_x_departments', 'oldCol' => 'departament_id', 'newCol' => 'unit_id', 'oldRef' => 'departaments', 'newRef' => 'units', 'oldName' => 'peoples_x_departments_departament_id_foreign', 'newName' => 'unit_tenants_unit_id_foreign', 'onDelete' => 'cascade'],
        ['table' => 'quotas', 'oldCol' => 'departament_id', 'newCol' => 'unit_id', 'oldRef' => 'departaments', 'newRef' => 'units', 'oldName' => 'quotas_departament_id_foreign', 'newName' => 'quotas_unit_id_foreign', 'onDelete' => 'cascade'],
        ['table' => 'quotas', 'oldCol' => 'peoples_x_departments_id', 'newCol' => 'unit_tenant_id', 'oldRef' => 'peoples_x_departments', 'newRef' => 'unit_tenants', 'oldName' => 'quotas_peoples_x_departments_id_foreign', 'newName' => 'quotas_unit_tenant_id_foreign', 'onDelete' => 'set null'],
        ['table' => 'visits', 'oldCol' => 'departament_id', 'newCol' => 'unit_id', 'oldRef' => 'departaments', 'newRef' => 'units', 'oldName' => 'visits_departament_id_foreign', 'newName' => 'visits_unit_id_foreign', 'onDelete' => 'cascade'],
        ['table' => 'water_readings', 'oldCol' => 'departament_id', 'newCol' => 'unit_id', 'oldRef' => 'departaments', 'newRef' => 'units', 'oldName' => 'water_readings_departament_id_foreign', 'newName' => 'water_readings_unit_id_foreign', 'onDelete' => 'cascade'],

        // Pivote inquilinos <-> unidades
        ['table' => 'peoples_x_departments', 'oldCol' => 'user_id', 'newCol' => 'user_id', 'oldRef' => 'users', 'newRef' => 'users', 'oldName' => 'peoples_x_departments_user_id_foreign', 'newName' => 'unit_tenants_user_id_foreign', 'onDelete' => 'cascade'],
        ['table' => 'peoples_x_departments', 'oldCol' => 'created_by', 'newCol' => 'created_by', 'oldRef' => 'users', 'newRef' => 'users', 'oldName' => 'peoples_x_departments_created_by_foreign', 'newName' => 'unit_tenants_created_by_foreign', 'onDelete' => 'cascade'],

        // Cargos extra <-> cuotas
        ['table' => 'charge_quota', 'oldCol' => 'department_charge_id', 'newCol' => 'unit_charge_id', 'oldRef' => 'department_charges', 'newRef' => 'unit_charges', 'oldName' => 'charge_quota_department_charge_id_foreign', 'newName' => 'charge_quota_unit_charge_id_foreign', 'onDelete' => 'cascade'],

        // Cargo extra -> gasto
        ['table' => 'department_charges', 'oldCol' => 'expense_id', 'newCol' => 'expense_id', 'oldRef' => 'expenses', 'newRef' => 'expenses', 'oldName' => 'department_charges_expense_id_foreign', 'newName' => 'unit_charges_expense_id_foreign', 'onDelete' => 'set null'],

        // Unidad -> propietario
        ['table' => 'departaments', 'oldCol' => 'user_id', 'newCol' => 'user_id', 'oldRef' => 'users', 'newRef' => 'users', 'oldName' => 'departaments_user_id_foreign', 'newName' => 'units_user_id_foreign', 'onDelete' => 'cascade'],
    ];

    /**
     * Índices: se eliminan con la nomenclatura vieja y se recrean con la nueva
     * (MariaDB 10.4 no soporta RENAME INDEX).
     */
    private array $indexes = [
        ['table' => 'airbnb_rents', 'old' => 'airbnb_rents_departament_id_foreign', 'new' => 'airbnb_rents_unit_id_foreign', 'oldCols' => ['departament_id'], 'newCols' => ['unit_id'], 'unique' => false],
        ['table' => 'bookings', 'old' => 'bookings_departament_id_foreign', 'new' => 'bookings_unit_id_foreign', 'oldCols' => ['departament_id'], 'newCols' => ['unit_id'], 'unique' => false],
        ['table' => 'credit_balances', 'old' => 'credit_balances_departament_id_index', 'new' => 'credit_balances_unit_id_index', 'oldCols' => ['departament_id'], 'newCols' => ['unit_id'], 'unique' => false],
        ['table' => 'credit_balances', 'old' => 'credit_balances_dept_month_year_unique', 'new' => 'credit_balances_unit_month_year_unique', 'oldCols' => ['departament_id', 'applicable_month', 'applicable_year'], 'newCols' => ['unit_id', 'applicable_month', 'applicable_year'], 'unique' => true],
        ['table' => 'credit_transactions', 'old' => 'credit_transactions_departament_id_foreign', 'new' => 'credit_transactions_unit_id_foreign', 'oldCols' => ['departament_id'], 'newCols' => ['unit_id'], 'unique' => false],
        ['table' => 'expenses', 'old' => 'expenses_departament_id_foreign', 'new' => 'expenses_unit_id_foreign', 'oldCols' => ['departament_id'], 'newCols' => ['unit_id'], 'unique' => false],
        ['table' => 'multas', 'old' => 'multas_departament_id_foreign', 'new' => 'multas_unit_id_foreign', 'oldCols' => ['departament_id'], 'newCols' => ['unit_id'], 'unique' => false],
        ['table' => 'quotas', 'old' => 'quotas_departament_id_foreign', 'new' => 'quotas_unit_id_foreign', 'oldCols' => ['departament_id'], 'newCols' => ['unit_id'], 'unique' => false],
        ['table' => 'quotas', 'old' => 'quotas_peoples_x_departments_id_foreign', 'new' => 'quotas_unit_tenant_id_foreign', 'oldCols' => ['peoples_x_departments_id'], 'newCols' => ['unit_tenant_id'], 'unique' => false],
        ['table' => 'visits', 'old' => 'visits_departament_id_foreign', 'new' => 'visits_unit_id_foreign', 'oldCols' => ['departament_id'], 'newCols' => ['unit_id'], 'unique' => false],
        ['table' => 'water_readings', 'old' => 'water_readings_departament_id_foreign', 'new' => 'water_readings_unit_id_foreign', 'oldCols' => ['departament_id'], 'newCols' => ['unit_id'], 'unique' => false],
        ['table' => 'charge_quota', 'old' => 'charge_quota_department_charge_id_quota_id_unique', 'new' => 'charge_quota_unit_charge_id_quota_id_unique', 'oldCols' => ['department_charge_id', 'quota_id'], 'newCols' => ['unit_charge_id', 'quota_id'], 'unique' => true],
        ['table' => 'department_charges', 'old' => 'department_charges_departament_id_status_index', 'new' => 'unit_charges_unit_id_status_index', 'oldCols' => ['departament_id', 'status'], 'newCols' => ['unit_id', 'status'], 'unique' => false],
        ['table' => 'department_charges', 'old' => 'department_charges_expense_id_foreign', 'new' => 'unit_charges_expense_id_foreign', 'oldCols' => ['expense_id'], 'newCols' => ['expense_id'], 'unique' => false],
        ['table' => 'departaments', 'old' => 'departaments_user_id_foreign', 'new' => 'units_user_id_foreign', 'oldCols' => ['user_id'], 'newCols' => ['user_id'], 'unique' => false],
        ['table' => 'peoples_x_departments', 'old' => 'peoples_x_departments_departament_id_foreign', 'new' => 'unit_tenants_unit_id_foreign', 'oldCols' => ['departament_id'], 'newCols' => ['unit_id'], 'unique' => false],
        ['table' => 'peoples_x_departments', 'old' => 'peoples_x_departments_user_id_foreign', 'new' => 'unit_tenants_user_id_foreign', 'oldCols' => ['user_id'], 'newCols' => ['user_id'], 'unique' => false],
        ['table' => 'peoples_x_departments', 'old' => 'peoples_x_departments_created_by_foreign', 'new' => 'unit_tenants_created_by_foreign', 'oldCols' => ['created_by'], 'newCols' => ['created_by'], 'unique' => false],
    ];

    private array $tables = [
        'departaments' => 'units',
        'peoples_x_departments' => 'unit_tenants',
        'department_charges' => 'unit_charges',
    ];

    public function up(): void
    {
        $this->migrate(true);
    }

    public function down(): void
    {
        $this->migrate(false);
    }

    private function migrate(bool $up): void
    {
        // 1. Soltar FKs (las viejas al subir, las nuevas al bajar).
        foreach ($this->foreignKeys as $fk) {
            $table = $up ? $fk['table'] : $this->forwardTable($fk['table']);
            $name = $up ? $fk['oldName'] : $fk['newName'];

            DB::statement("ALTER TABLE `{$table}` DROP FOREIGN KEY `{$name}`");
        }

        // 2. Soltar índices con la nomenclatura actual.
        foreach ($this->indexes as $index) {
            $table = $up ? $index['table'] : $this->forwardTable($index['table']);
            $name = $up ? $index['old'] : $index['new'];

            DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$name}`");
        }

        // 3. Renombrar tablas en una sola sentencia para evitar colisiones.
        $pair = $up ? $this->tables : array_flip($this->tables);
        $statements = [];
        foreach ($pair as $from => $to) {
            $statements[] = "`{$from}` TO `{$to}`";
        }
        DB::statement('RENAME TABLE '.implode(', ', $statements));

        // 4. Renombrar columnas (ya sobre los nombres definitivos de tabla).
        foreach ($this->foreignKeys as $fk) {
            if ($fk['oldCol'] === $fk['newCol']) {
                continue;
            }

            $table = $up ? $this->forwardTable($fk['table']) : $fk['table'];
            $from = $up ? $fk['oldCol'] : $fk['newCol'];
            $to = $up ? $fk['newCol'] : $fk['oldCol'];

            $this->renameColumn($table, $from, $to);
        }

        // 5. Recrear índices con la nomenclatura destino.
        foreach ($this->indexes as $index) {
            $table = $up ? $this->forwardTable($index['table']) : $index['table'];
            $name = $up ? $index['new'] : $index['old'];
            $columns = $up ? $index['newCols'] : $index['oldCols'];
            $unique = $index['unique'] ? 'UNIQUE ' : '';
            $cols = implode('`, `', $columns);

            DB::statement("ALTER TABLE `{$table}` ADD {$unique}INDEX `{$name}` (`{$cols}`)");
        }

        // 6. Re-crear FKs con los nombres definitivos.
        foreach ($this->foreignKeys as $fk) {
            $table = $up ? $this->forwardTable($fk['table']) : $fk['table'];
            $column = $up ? $fk['newCol'] : $fk['oldCol'];
            $refTable = $up ? $fk['newRef'] : $fk['oldRef'];
            $name = $up ? $fk['newName'] : $fk['oldName'];

            DB::statement(
                "ALTER TABLE `{$table}` ADD CONSTRAINT `{$name}` ".
                "FOREIGN KEY (`{$column}`) REFERENCES `{$refTable}` (`id`) ON DELETE {$fk['onDelete']}"
            );
        }
    }

    private function reverseTable(string $table): string
    {
        foreach ($this->tables as $old => $new) {
            if ($table === $new) {
                return $old;
            }
        }

        return $table;
    }

    private function forwardTable(string $table): string
    {
        return $this->tables[$table] ?? $table;
    }

    /**
     * MariaDB 10.4 no soporta RENAME COLUMN; CHANGE COLUMN exige la definición
     * completa, así que la leemos de information_schema.
     */
    private function renameColumn(string $table, string $from, string $to): void
    {
        $column = DB::selectOne(
            'SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $from]
        );

        $definition = $column->COLUMN_TYPE;
        $definition .= $column->IS_NULLABLE === 'NO' ? ' NOT NULL' : ' NULL';

        if ($column->COLUMN_DEFAULT !== null && $column->COLUMN_DEFAULT !== 'NULL') {
            $default = $column->COLUMN_DEFAULT;
            $definition .= is_numeric($default) ? " DEFAULT {$default}" : " DEFAULT '{$default}'";
        }

        if ($column->EXTRA) {
            $definition .= ' '.$column->EXTRA;
        }

        DB::statement("ALTER TABLE `{$table}` CHANGE COLUMN `{$from}` `{$to}` {$definition}");
    }
};
