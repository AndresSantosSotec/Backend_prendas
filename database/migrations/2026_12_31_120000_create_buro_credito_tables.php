<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('clientes')) {
            Schema::table('clientes', function (Blueprint $table) {
                if (!Schema::hasColumn('clientes', 'nacionalidad')) {
                    $table->string('nacionalidad', 2)->default('GT')->after('dpi');
                }
                if (!Schema::hasColumn('clientes', 'apellido_casada')) {
                    $table->string('apellido_casada', 80)->nullable()->after('apellidos');
                }
                if (!Schema::hasColumn('clientes', 'no_igss')) {
                    $table->string('no_igss', 20)->nullable()->after('nit');
                }
            });
        }

        if (Schema::hasTable('creditos_prendarios') && !Schema::hasColumn('creditos_prendarios', 'destino_credito_id')) {
            Schema::table('creditos_prendarios', function (Blueprint $table) {
                $table->unsignedBigInteger('destino_credito_id')->nullable()->after('plan_interes_id');
            });
        }

        if (!Schema::hasTable('tb_buro_instituciones')) {
            Schema::create('tb_buro_instituciones', function (Blueprint $table) {
                $table->unsignedTinyInteger('id')->primary();
                $table->string('nombre_corto', 30);
                $table->string('nombre_completo', 120);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('tb_infoinstituciones_buro')) {
            Schema::create('tb_infoinstituciones_buro', function (Blueprint $table) {
                $table->id();
                $table->unsignedTinyInteger('id_buro');
                $table->unsignedBigInteger('id_institucion')->default(1);
                $table->string('codigo', 20)->nullable();
                $table->timestamps();
                $table->unique(['id_buro', 'id_institucion'], 'uk_buro_institucion');
            });
        }

        if (!Schema::hasTable('tb_condicioncredito')) {
            Schema::create('tb_condicioncredito', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('min_dia');
                $table->unsignedInteger('max_dia');
                $table->string('cod_crediref', 3);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('tb_cre_periodos')) {
            Schema::create('tb_cre_periodos', function (Blueprint $table) {
                $table->id();
                $table->string('cod_msplus', 20)->unique();
                $table->string('cod_crediref', 3);
                $table->string('cod_transunion', 5);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('tb_destinos_creditos')) {
            Schema::create('tb_destinos_creditos', function (Blueprint $table) {
                $table->id();
                $table->string('nombre', 120);
                $table->string('cod_crediref', 5);
                $table->boolean('es_default')->default(false);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('tb_tipos_garantias')) {
            Schema::create('tb_tipos_garantias', function (Blueprint $table) {
                $table->id();
                $table->string('nombre', 80);
                $table->string('cod_crediref', 5)->default('099');
                $table->string('cod_transunion', 8)->default('PRN');
                $table->boolean('es_default')->default(false);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('tb_municipios')) {
            Schema::create('tb_municipios', function (Blueprint $table) {
                $table->id();
                $table->string('codigo', 10)->nullable();
                $table->string('nombre', 120);
                $table->string('departamento', 80)->nullable();
                $table->string('cod_crediref', 8)->default('10001');
                $table->timestamps();
                $table->index('nombre');
            });
        }

        $now = now();

        if (DB::table('tb_buro_instituciones')->count() === 0) {
            DB::table('tb_buro_instituciones')->insert([
                ['id' => 1, 'nombre_corto' => 'Crediref', 'nombre_completo' => 'Crediref', 'created_at' => $now, 'updated_at' => $now],
                ['id' => 2, 'nombre_corto' => 'TransUnion', 'nombre_completo' => 'TransUnion Guatemala', 'created_at' => $now, 'updated_at' => $now],
            ]);
        }

        foreach ([1, 2] as $idBuro) {
            $existe = DB::table('tb_infoinstituciones_buro')
                ->where('id_buro', $idBuro)
                ->where('id_institucion', 1)
                ->exists();
            if (!$existe) {
                DB::table('tb_infoinstituciones_buro')->insert([
                    'id_buro' => $idBuro,
                    'id_institucion' => 1,
                    'codigo' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        if (DB::table('tb_condicioncredito')->count() === 0) {
            $rangos = [
                [1, 30, '1'],
                [31, 60, '2'],
                [61, 90, '3'],
                [91, 120, '4'],
                [121, 180, '5'],
                [181, 360, '6'],
                [361, 99999, '7'],
            ];
            foreach ($rangos as [$min, $max, $cod]) {
                DB::table('tb_condicioncredito')->insert([
                    'min_dia' => $min,
                    'max_dia' => $max,
                    'cod_crediref' => $cod,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        if (DB::table('tb_cre_periodos')->count() === 0) {
            $periodos = [
                ['mensual', 'M', 'MEN'],
                ['quincenal', 'Q', 'QUIN'],
                ['semanal', 'S', 'SEM'],
                ['diario', 'D', 'MEN'],
                ['trimestral', 'T', 'TRI'],
                ['vencimiento', 'V', 'VEN'],
            ];
            foreach ($periodos as [$ms, $crd, $tu]) {
                DB::table('tb_cre_periodos')->insert([
                    'cod_msplus' => $ms,
                    'cod_crediref' => $crd,
                    'cod_transunion' => $tu,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        if (DB::table('tb_destinos_creditos')->count() === 0) {
            DB::table('tb_destinos_creditos')->insert([
                'nombre' => 'Empeño / consumo',
                'cod_crediref' => '001',
                'es_default' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        if (DB::table('tb_tipos_garantias')->count() === 0) {
            DB::table('tb_tipos_garantias')->insert([
                [
                    'nombre' => 'Prendaria',
                    'cod_crediref' => '099',
                    'cod_transunion' => 'PRN',
                    'es_default' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'nombre' => 'Sin garantía específica',
                    'cod_crediref' => '099',
                    'cod_transunion' => 'AVAL',
                    'es_default' => false,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);
        }

        if (DB::table('tb_municipios')->count() === 0) {
            $municipios = [
                ['01001', 'Guatemala', 'Guatemala', '01001'],
                ['01002', 'Santa Catarina Pinula', 'Guatemala', '01002'],
                ['01008', 'Mixco', 'Guatemala', '01008'],
                ['01010', 'Villa Nueva', 'Guatemala', '01010'],
                ['02001', 'Guastatoya', 'El Progreso', '02001'],
                ['03001', 'Antigua Guatemala', 'Sacatepequez', '03001'],
                ['04001', 'Chimaltenango', 'Chimaltenango', '04001'],
                ['05001', 'Escuintla', 'Escuintla', '05001'],
                ['06001', 'Cuilapa', 'Santa Rosa', '06001'],
                ['07001', 'Solola', 'Solola', '07001'],
                ['08001', 'Totonicapan', 'Totonicapan', '08001'],
                ['09001', 'Quetzaltenango', 'Quetzaltenango', '09001'],
                ['10001', 'Mazatenango', 'Suchitepequez', '10001'],
                ['11001', 'Retalhuleu', 'Retalhuleu', '11001'],
                ['12001', 'San Marcos', 'San Marcos', '12001'],
                ['13001', 'Huehuetenango', 'Huehuetenango', '13001'],
                ['14001', 'Santa Cruz del Quiche', 'Quiche', '14001'],
                ['15001', 'Salama', 'Baja Verapaz', '15001'],
                ['16001', 'Coban', 'Alta Verapaz', '16001'],
                ['17001', 'Flores', 'Peten', '17001'],
                ['18001', 'Puerto Barrios', 'Izabal', '18001'],
                ['19001', 'Zacapa', 'Zacapa', '19001'],
                ['20001', 'Chiquimula', 'Chiquimula', '20001'],
                ['20005', 'Esquipulas', 'Chiquimula', '20005'],
                ['21001', 'Jalapa', 'Jalapa', '21001'],
                ['22001', 'Jutiapa', 'Jutiapa', '22001'],
                ['10001', 'No especificado', null, '10001'],
            ];
            foreach ($municipios as [$codigo, $nombre, $depto, $cod]) {
                DB::table('tb_municipios')->insert([
                    'codigo' => $codigo,
                    'nombre' => $nombre,
                    'departamento' => $depto,
                    'cod_crediref' => $cod,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tb_municipios');
        Schema::dropIfExists('tb_tipos_garantias');
        Schema::dropIfExists('tb_destinos_creditos');
        Schema::dropIfExists('tb_cre_periodos');
        Schema::dropIfExists('tb_condicioncredito');
        Schema::dropIfExists('tb_infoinstituciones_buro');
        Schema::dropIfExists('tb_buro_instituciones');

        if (Schema::hasTable('creditos_prendarios') && Schema::hasColumn('creditos_prendarios', 'destino_credito_id')) {
            Schema::table('creditos_prendarios', function (Blueprint $table) {
                $table->dropColumn('destino_credito_id');
            });
        }

        if (Schema::hasTable('clientes')) {
            Schema::table('clientes', function (Blueprint $table) {
                foreach (['nacionalidad', 'apellido_casada', 'no_igss'] as $col) {
                    if (Schema::hasColumn('clientes', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
