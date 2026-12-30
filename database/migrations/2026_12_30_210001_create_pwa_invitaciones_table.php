<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('pwa_invitaciones')) {
            Schema::create('pwa_invitaciones', function (Blueprint $table) {
                $table->id();
                $table->string('token_hash', 64)->unique();
                $table->string('token_preview', 16);
                $table->string('etiqueta', 120)->nullable();
                $table->foreignId('sucursal_id')->nullable()->constrained('sucursales')->nullOnDelete();
                $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedInteger('max_usos')->default(1);
                $table->unsignedInteger('usos_actuales')->default(0);
                $table->timestamp('expira_en')->nullable();
                $table->timestamp('revocado_en')->nullable();
                $table->timestamp('ultimo_uso_en')->nullable();
                $table->timestamps();

                $table->index(['revocado_en', 'expira_en'], 'idx_pwa_inv_estado');
            });
        }

        if (Schema::hasTable('configuraciones_sistema')) {
            $exists = DB::table('configuraciones_sistema')
                ->where('clave', 'pwa_solo_app_instalada')
                ->exists();

            if (!$exists) {
                $now = now();
                DB::table('configuraciones_sistema')->insert([
                    'clave' => 'pwa_solo_app_instalada',
                    'valor' => 'false',
                    'tipo' => 'boolean',
                    'grupo' => 'pwa',
                    'descripcion' => 'Restringe el acceso web normal obligando a abrir DigiPrenda desde la PWA instalada o Electron (SuperAdmin puede entrar).',
                    'editable_por_usuario' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('configuraciones_sistema')) {
            DB::table('configuraciones_sistema')
                ->where('clave', 'pwa_solo_app_instalada')
                ->delete();
        }

        Schema::dropIfExists('pwa_invitaciones');
    }
};
