<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasTable('cli_pep')) {
            Schema::create('cli_pep', function (Blueprint $table) {
                $table->id();
                $table->foreignId('id_cliente')->constrained('clientes')->cascadeOnDelete()->comment('Referencia al cliente');
                $table->string('entidad');
                $table->string('puesto');
                $table->string('paisEntidad')->default('Guatemala')->comment('País de la entidad');
                $table->string('origen')->nullable()->comment('Origen de los fondos o bienes');
                $table->timestamps();
                $table->softDeletes();

                $table->index('id_cliente');
            });
        }

        if (!Schema::hasTable('cli_complementos_pep')) {
            Schema::create('cli_complementos_pep', function (Blueprint $table) {
                $table->id();
                $table->foreignId('id_cliente')->constrained('clientes')->cascadeOnDelete()->comment('Referencia al cliente');
                $table->string('tipo')->comment('Tipo de vínculo con la PEP: parentesco o asociado');
                $table->string('parentesco')->nullable()->comment('Parentesco con la PEP, si aplica');
                $table->string('motivoAsociacion')->nullable()->comment('Motivo de la asociación con la PEP, si aplica');
                $table->string('detalleOtro')->nullable()->comment('Detalle de otro parentesco o motivo, si aplica');
                $table->string('primerNombre');
                $table->string('segundoNombre')->nullable();
                $table->string('otrosNombres')->nullable();
                $table->string('primerApellido');
                $table->string('segundoApellido')->nullable();
                $table->string('apellidoCasada')->nullable();
                $table->enum('genero', ['masculino', 'femenino']);
                $table->enum('condicion', ['nacional', 'extranjero']);
                $table->string('entidad');
                $table->string('puesto');
                $table->string('pais')->default('Guatemala')->comment('País de la entidad');
                $table->enum('estado', ['activo', 'inactivo'])->default('activo')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index('id_cliente');
            });
        }

        if (Schema::hasTable('clientes')) {
            Schema::table('clientes', function (Blueprint $table) {
                if (!Schema::hasColumn('clientes', 'es_cpe')) {
                    $table->boolean('es_cpe')->default(false);
                }
                if (!Schema::hasColumn('clientes', 'es_pep')) {
                    $table->boolean('es_pep')->default(false);
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cli_complementos_pep');
        Schema::dropIfExists('cli_pep');
    }
};
