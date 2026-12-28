<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function indexExists(string $table, string $indexName): bool
    {
        try {
            $driver = DB::getDriverName();
            if ($driver === 'mysql' || $driver === 'mariadb') {
                $rows = DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$indexName]);
                return count($rows) > 0;
            }
            if ($driver === 'sqlite') {
                $rows = DB::select("PRAGMA index_list('{$table}')");
                foreach ($rows as $row) {
                    if (($row->name ?? '') === $indexName) {
                        return true;
                    }
                }
            }
        } catch (\Throwable $e) {
            return true;
        }
        return false;
    }

    public function up(): void
    {
        $definitions = [
            ['creditos_prendarios', ['sucursal_id', 'estado', 'fecha_vencimiento'], 'idx_rep_cp_suc_est_venc'],
            ['creditos_prendarios', ['tasador_id', 'fecha_desembolso'], 'idx_rep_cp_tas_desem'],
            ['credito_movimientos', ['sucursal_id', 'estado', 'fecha_movimiento', 'tipo_movimiento'], 'idx_rep_cm_suc_est_fec_tip'],
            ['credito_movimientos', ['credito_prendario_id', 'fecha_movimiento'], 'idx_rep_cm_cred_fec'],
            ['prendas', ['sucursal_id', 'estado', 'categoria_producto_id'], 'idx_rep_pr_suc_est_cat'],
            ['prendas', ['credito_prendario_id', 'estado'], 'idx_rep_pr_cred_est'],
        ];

        foreach ($definitions as [$table, $cols, $name]) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            $allExist = true;
            foreach ($cols as $col) {
                if (!Schema::hasColumn($table, $col)) {
                    $allExist = false;
                    break;
                }
            }
            if ($allExist && !$this->indexExists($table, $name)) {
                Schema::table($table, function (Blueprint $t) use ($cols, $name) {
                    $t->index($cols, $name);
                });
            }
        }
    }

    public function down(): void
    {
        $definitions = [
            ['creditos_prendarios', 'idx_rep_cp_suc_est_venc'],
            ['creditos_prendarios', 'idx_rep_cp_tas_desem'],
            ['credito_movimientos', 'idx_rep_cm_suc_est_fec_tip'],
            ['credito_movimientos', 'idx_rep_cm_cred_fec'],
            ['prendas', 'idx_rep_pr_suc_est_cat'],
            ['prendas', 'idx_rep_pr_cred_est'],
        ];

        foreach ($definitions as [$table, $name]) {
            if (Schema::hasTable($table) && $this->indexExists($table, $name)) {
                Schema::table($table, function (Blueprint $t) use ($name) {
                    $t->dropIndex($name);
                });
            }
        }
    }
};
