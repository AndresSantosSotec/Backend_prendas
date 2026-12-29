<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tablas = [
            'compras_operativas',
            'af_activos',
            'nom_pagos',
            'nom_periodos',
            'movimiento_cajas',
        ];

        foreach ($tablas as $tabla) {
            if (Schema::hasTable($tabla) && !Schema::hasColumn($tabla, 'deleted_at')) {
                Schema::table($tabla, function (Blueprint $table) {
                    $table->softDeletes();
                });
            }
        }

        if (
            Schema::hasTable('auditoria_logs')
            && Schema::hasColumn('auditoria_logs', 'tiempo_respuesta_ms')
            && in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)
        ) {
            DB::statement('ALTER TABLE auditoria_logs MODIFY tiempo_respuesta_ms DECIMAL(10,2) NULL');
        }
    }

    public function down(): void
    {
        // Migración aditiva de auditoría: no se eliminan columnas deleted_at para preservar trazabilidad.
    }
};
