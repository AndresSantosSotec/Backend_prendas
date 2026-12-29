<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('notificaciones_usuario_estado')) {
            Schema::create('notificaciones_usuario_estado', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('notificacion_id');
                $table->unsignedBigInteger('user_id');
                $table->boolean('leida')->default(false);
                $table->timestamp('leida_en')->nullable();
                $table->boolean('eliminada')->default(false);
                $table->timestamp('eliminada_en')->nullable();
                $table->timestamps();

                $table->unique(['notificacion_id', 'user_id'], 'notif_user_estado_unique');
                $table->index(['user_id', 'eliminada', 'leida'], 'notif_user_estado_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('notificaciones_usuario_estado');
    }
};
