<?php

namespace Tests\Feature;

use App\Models\Sucursal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class PoblarDemoDesdeSqlCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_exportar_sql_limpio_excluye_logs_y_base64(): void
    {
        $tmpDir = sys_get_temp_dir();
        $src = $tmpDir . DIRECTORY_SEPARATOR . 'demo_src_' . uniqid() . '.sql';
        $dst = $tmpDir . DIRECTORY_SEPARATOR . 'demo_dst_' . uniqid() . '.sql';

        $fakeBase64 = 'data:image/jpeg;base64,' . str_repeat('QUJDREVG', 50);
        $escapedBase64 = 'data:image\\\\/jpeg;base64,\\\\/9j\\\\/' . str_repeat('QUJDREVG', 50);
        $sql = <<<SQL
CREATE TABLE `sucursales` (`id` bigint unsigned NOT NULL);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (1, '2025_01_01_test', 1);
INSERT INTO `auditoria_logs` (`id`, `accion`) VALUES (1, 'login');
INSERT INTO `system_error_logs` (`id`, `message`) VALUES (1, 'err');
INSERT INTO `sucursales` (`id`, `codigo`, `nombre`, `direccion`, `telefono`, `activa`) VALUES
(99, 'SUC-DEMO', 'Sucursal Demo', 'Zona 1', '22229999', 1);
INSERT INTO `prendas` (`id`, `descripcion`, `fotos`, `foto_principal`) VALUES
(10, 'Cadena de oro', '[\"{$escapedBase64}\"]', '{$fakeBase64}');
SQL;
        file_put_contents($src, $sql);

        try {
            $exit = Artisan::call('demo:poblar', [
                'file' => $src,
                '--exportar' => $dst,
            ]);
            $this->assertSame(0, $exit);
            $this->assertFileExists($dst);

            $limpio = (string) file_get_contents($dst);
            $this->assertStringNotContainsString('CREATE TABLE', $limpio);
            $this->assertStringNotContainsString('auditoria_logs', $limpio);
            $this->assertStringNotContainsString('system_error_logs', $limpio);
            $this->assertStringNotContainsString('migrations', $limpio);
            $this->assertStringNotContainsString('data:image/', $limpio);
            $this->assertStringContainsString('INSERT IGNORE INTO `sucursales`', $limpio);
            $this->assertStringContainsString('SUC-DEMO', $limpio);
            $this->assertStringContainsString('Cadena de oro', $limpio);
        } finally {
            @unlink($src);
            @unlink($dst);
        }
    }

    public function test_carga_directa_en_bd_inserta_datos_validos_sin_errores(): void
    {
        $tmpDir = sys_get_temp_dir();
        $src = $tmpDir . DIRECTORY_SEPARATOR . 'demo_load_' . uniqid() . '.sql';

        $sql = <<<SQL
INSERT INTO `auditoria_logs` (`id`, `accion`) VALUES (1, 'omitir');
INSERT INTO `sucursales` (`id`, `codigo`, `nombre`, `direccion`, `telefono`, `activa`) VALUES
(99, 'SUC-SQL', 'Sucursal desde SQL', 'Zona 10', '22334455', 1);
SQL;
        file_put_contents($src, $sql);

        try {
            $exit = Artisan::call('demo:poblar', [
                'file' => $src,
                '--force' => true,
            ]);
            $this->assertSame(0, $exit);
            $this->assertTrue(Sucursal::where('codigo', 'SUC-SQL')->exists());
        } finally {
            @unlink($src);
        }
    }
}
