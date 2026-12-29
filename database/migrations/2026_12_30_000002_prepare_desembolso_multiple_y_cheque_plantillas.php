<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->extenderMediosDesembolso();
        $this->extenderMovimientosBancarios();
        $this->extenderCreditos();
        $this->crearPlantillasCheque();
        $this->sembrarPlantillasDefault();
        $this->asegurarPermisoAliasReimpresion();
    }

    public function down(): void
    {
        // Aditiva: no se eliminan columnas ni plantillas para no perder trazabilidad.
    }

    private function extenderMediosDesembolso(): void
    {
        if (!Schema::hasTable('credito_desembolso_medios')) {
            return;
        }

        Schema::table('credito_desembolso_medios', function (Blueprint $table) {
            if (!Schema::hasColumn('credito_desembolso_medios', 'sucursal_id')) {
                $table->unsignedBigInteger('sucursal_id')->nullable()->index();
            }
            if (!Schema::hasColumn('credito_desembolso_medios', 'banco_id')) {
                $table->unsignedBigInteger('banco_id')->nullable()->index();
            }
            if (!Schema::hasColumn('credito_desembolso_medios', 'fecha_transferencia')) {
                $table->date('fecha_transferencia')->nullable();
            }
            if (!Schema::hasColumn('credito_desembolso_medios', 'cuenta_destino_cliente')) {
                $table->string('cuenta_destino_cliente', 100)->nullable();
            }
        });
    }

    private function extenderMovimientosBancarios(): void
    {
        if (!Schema::hasTable('banco_movimientos')) {
            return;
        }

        Schema::table('banco_movimientos', function (Blueprint $table) {
            if (!Schema::hasColumn('banco_movimientos', 'credito_prendario_id')) {
                $table->unsignedBigInteger('credito_prendario_id')->nullable()->index();
            }
            if (!Schema::hasColumn('banco_movimientos', 'desembolso_medio_id')) {
                $table->unsignedBigInteger('desembolso_medio_id')->nullable()->index();
            }
            if (!Schema::hasColumn('banco_movimientos', 'cheque_reemplazado_id')) {
                $table->unsignedBigInteger('cheque_reemplazado_id')->nullable()->index();
            }
        });

        if (Schema::hasColumn('banco_movimientos', 'cantidad_letras')
            && in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)
        ) {
            DB::statement('ALTER TABLE banco_movimientos MODIFY cantidad_letras VARCHAR(400) NULL');
        }

        $this->asegurarUnicoNumeroCheque();
    }

    private function extenderCreditos(): void
    {
        if (!Schema::hasTable('creditos_prendarios')) {
            return;
        }

        if (!Schema::hasColumn('creditos_prendarios', 'clasificacion_desembolso')) {
            Schema::table('creditos_prendarios', function (Blueprint $table) {
                $table->char('clasificacion_desembolso', 1)->nullable();
            });
        }
    }

    private function crearPlantillasCheque(): void
    {
        if (Schema::hasTable('cheque_plantillas')) {
            return;
        }

        Schema::create('cheque_plantillas', function (Blueprint $table) {
            $table->id();
            $table->string('organizacion_code', 50)->default('01');
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->unsignedBigInteger('banco_id')->nullable();
            $table->unsignedBigInteger('cuenta_bancaria_id')->nullable();
            $table->string('nombre', 120);
            $table->string('modo', 20)->default('COORDENADAS');
            $table->json('config_mm')->nullable();
            $table->longText('html_template')->nullable();
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->index(
                ['organizacion_code', 'sucursal_id', 'cuenta_bancaria_id', 'banco_id', 'activo'],
                'idx_chq_plt_jerarquia'
            );
        });
    }

    private function sembrarPlantillasDefault(): void
    {
        if (!Schema::hasTable('cheque_plantillas')) {
            return;
        }

        $ahora = now();
        $organizacion = '01';
        if (Schema::hasTable('configuraciones_sistema')) {
            $organizacion = (string) (DB::table('configuraciones_sistema')->where('clave', 'organizacion_code')->value('valor') ?: '01');
        }

        $existeCoordenadas = DB::table('cheque_plantillas')
            ->where('organizacion_code', $organizacion)
            ->whereNull('sucursal_id')
            ->whereNull('banco_id')
            ->whereNull('cuenta_bancaria_id')
            ->where('modo', 'COORDENADAS')
            ->where('nombre', 'Plantilla default de cheque')
            ->exists();

        if (!$existeCoordenadas) {
            DB::table('cheque_plantillas')->insert([
                'organizacion_code' => $organizacion,
                'sucursal_id' => null,
                'banco_id' => null,
                'cuenta_bancaria_id' => null,
                'nombre' => 'Plantilla default de cheque',
                'modo' => 'COORDENADAS',
                'config_mm' => json_encode($this->configMmDefault(), JSON_UNESCAPED_UNICODE),
                'html_template' => null,
                'activo' => true,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        }

        $existeHtml = DB::table('cheque_plantillas')
            ->where('organizacion_code', $organizacion)
            ->whereNull('sucursal_id')
            ->whereNull('banco_id')
            ->whereNull('cuenta_bancaria_id')
            ->where('modo', 'HTML_CUSTOM')
            ->where('nombre', 'Voucher institucional de cheque')
            ->exists();

        if (!$existeHtml) {
            DB::table('cheque_plantillas')->insert([
                'organizacion_code' => $organizacion,
                'sucursal_id' => null,
                'banco_id' => null,
                'cuenta_bancaria_id' => null,
                'nombre' => 'Voucher institucional de cheque',
                'modo' => 'HTML_CUSTOM',
                'config_mm' => null,
                'html_template' => null,
                'activo' => true,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        }
    }

    private function asegurarPermisoAliasReimpresion(): void
    {
        if (!Schema::hasTable('permissions')) {
            return;
        }

        $aliasId = DB::table('permissions')
            ->where('modulo', 'bancos')
            ->where('accion', 'cheques.reimprimir')
            ->value('id');

        if (!$aliasId) {
            $aliasId = DB::table('permissions')->insertGetId([
                'modulo' => 'bancos',
                'accion' => 'cheques.reimprimir',
                'descripcion' => 'Alias de bancos.reimprimir_cheque para reimprimir cheques ya emitidos',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $permisoActualId = DB::table('permissions')
            ->where('modulo', 'bancos')
            ->where('accion', 'reimprimir_cheque')
            ->value('id');

        if (!$permisoActualId || !Schema::hasTable('user_permissions')) {
            return;
        }

        $usuarios = DB::table('user_permissions')
            ->where('permission_id', $permisoActualId)
            ->pluck('user_id');

        foreach ($usuarios as $userId) {
            $yaTiene = DB::table('user_permissions')
                ->where('user_id', $userId)
                ->where('permission_id', $aliasId)
                ->exists();

            if (!$yaTiene) {
                $fila = [
                    'user_id' => $userId,
                    'permission_id' => $aliasId,
                ];
                if (Schema::hasColumn('user_permissions', 'created_at')) {
                    $fila['created_at'] = now();
                    $fila['updated_at'] = now();
                }
                DB::table('user_permissions')->insert($fila);
            }
        }
    }

    private function asegurarUnicoNumeroCheque(): void
    {
        if ($this->indiceExiste('banco_movimientos', 'uq_bco_mov_cta_tipo_doc')) {
            return;
        }

        $duplicados = DB::table('banco_movimientos')
            ->select('cuenta_bancaria_id', 'tipo', 'numero_documento', DB::raw('COUNT(*) as total'))
            ->groupBy('cuenta_bancaria_id', 'tipo', 'numero_documento')
            ->having('total', '>', 1)
            ->limit(5)
            ->get();

        if ($duplicados->isNotEmpty()) {
            return;
        }

        Schema::table('banco_movimientos', function (Blueprint $table) {
            $table->unique(['cuenta_bancaria_id', 'tipo', 'numero_documento'], 'uq_bco_mov_cta_tipo_doc');
        });
    }

    private function indiceExiste(string $tabla, string $indice): bool
    {
        $driver = Schema::getConnection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $filas = DB::select('SHOW INDEX FROM `' . $tabla . '` WHERE Key_name = ?', [$indice]);
            return $filas !== [];
        }

        if ($driver === 'sqlite') {
            $filas = DB::select("PRAGMA index_list('" . $tabla . "')");
            foreach ($filas as $fila) {
                if (($fila->name ?? null) === $indice) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Coordenadas de partida en milímetros sobre hoja Letter.
     * Son calibrables; no representan la chequera de un banco concreto.
     */
    private function configMmDefault(): array
    {
        return [
            'calibrable' => true,
            'ancho_mm' => 215.9,
            'alto_mm' => 279.4,
            'orientacion' => 'portrait',
            'fuente' => 'DejaVu Sans',
            'tamano_fuente' => 10,
            'campos' => [
                'lugar_y_fecha' => ['x_mm' => 118, 'y_mm' => 18, 'width_mm' => 82, 'align' => 'right', 'font_size' => 9, 'bold' => false],
                'monto_numero' => ['x_mm' => 155, 'y_mm' => 32, 'width_mm' => 45, 'align' => 'right', 'font_size' => 11, 'bold' => true],
                'beneficiario' => ['x_mm' => 28, 'y_mm' => 42, 'width_mm' => 150, 'align' => 'left', 'font_size' => 10, 'bold' => true],
                'monto_letras' => ['x_mm' => 22, 'y_mm' => 52, 'width_mm' => 175, 'align' => 'left', 'font_size' => 9, 'bold' => false],
                'no_negociable' => ['x_mm' => 22, 'y_mm' => 64, 'width_mm' => 50, 'align' => 'left', 'font_size' => 9, 'bold' => true],
                'voucher_numero' => ['x_mm' => 18, 'y_mm' => 118, 'width_mm' => 40, 'align' => 'left', 'font_size' => 9, 'bold' => true],
                'voucher_banco_cuenta' => ['x_mm' => 60, 'y_mm' => 118, 'width_mm' => 90, 'align' => 'left', 'font_size' => 8, 'bold' => false],
                'voucher_poliza' => ['x_mm' => 155, 'y_mm' => 118, 'width_mm' => 42, 'align' => 'right', 'font_size' => 8, 'bold' => false],
                'voucher_empeno' => ['x_mm' => 18, 'y_mm' => 126, 'width_mm' => 70, 'align' => 'left', 'font_size' => 8, 'bold' => false],
                'voucher_fecha' => ['x_mm' => 100, 'y_mm' => 126, 'width_mm' => 40, 'align' => 'left', 'font_size' => 8, 'bold' => false],
                'voucher_concepto' => ['x_mm' => 18, 'y_mm' => 134, 'width_mm' => 180, 'align' => 'left', 'font_size' => 8, 'bold' => false],
            ],
        ];
    }
};
