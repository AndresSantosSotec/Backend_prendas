<?php

namespace App\Console\Commands;

use App\Services\Security\ControlAccesoSistemaService;
use Illuminate\Console\Command;

class ExpirarUsuariosTemporalesCommand extends Command
{
    protected $signature = 'usuarios:expirar-temporales';

    protected $description = 'Desactiva, revoca tokens e invalida usuarios temporales/demo cuyo tiempo de expiración ya venció.';

    public function handle(ControlAccesoSistemaService $control): int
    {
        $cantidad = $control->expirarTodosLosVencidos();
        $this->info("Usuarios temporales expirados procesados: {$cantidad}");

        return self::SUCCESS;
    }
}
