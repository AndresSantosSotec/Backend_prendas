<?php

namespace App\Console\Commands;

use App\Models\ConfiguracionSistema;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PoblarDemoDesdeSqlCommand extends Command
{
    protected $signature = 'demo:poblar
        {file? : Ruta al archivo .sql de respaldo (original o limpio)}
        {--exportar= : Genera un archivo .sql limpio y liviano en esta ruta sin modificar la BD}
        {--limpiar-tablas : Vacía las tablas de negocio incluidas antes de insertar}
        {--force : Ejecuta sin confirmación interactiva}';

    protected $description = 'Limpia en streaming un dump SQL pesado de MariaDB (sin logs ni fotos base64) para generar un SQL liviano o poblar la BD demo';

    /**
     * Tablas técnicas, de logs, sesiones o permisos legacy que NO deben copiarse a una demo.
     */
    private const EXCLUDED_TABLES = [
        'auditoria_logs',
        'auditoria_creditos',
        'system_error_logs',
        'prenda_imagenes',
        'migrations',
        'cache',
        'cache_locks',
        'sessions',
        'jobs',
        'failed_jobs',
        'job_batches',
        'personal_access_tokens',
        'idempotency_keys',
        'codigos_prereservados',
        'permissions',
        'user_permissions',
        'password_reset_tokens',
    ];

    public function handle(): int
    {
        $file = trim((string) $this->argument('file'));
        if ($file === '') {
            $this->error('Debes indicar la ruta del archivo .sql. Ejemplo: php artisan demo:poblar "d:\Descargas\ebsvnkfs_avanza (4).sql" --exportar="d:\Descargas\demo_limpio.sql"');
            return self::FAILURE;
        }

        if (!is_file($file) || !is_readable($file)) {
            $this->error("No se puede leer el archivo SQL: {$file}");
            return self::FAILURE;
        }

        $exportarPath = $this->option('exportar') ? trim((string) $this->option('exportar')) : null;
        if ($exportarPath !== null && $exportarPath !== '') {
            return $this->exportarSqlLimpio($file, $exportarPath);
        }

        return $this->cargarDirectoEnBd($file);
    }

    private function exportarSqlLimpio(string $sourcePath, string $destPath): int
    {
        $dir = dirname($destPath);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            $this->error("No se pudo crear el directorio destino: {$dir}");
            return self::FAILURE;
        }

        $out = @fopen($destPath, 'wb');
        if ($out === false) {
            $this->error("No se pudo abrir para escritura el archivo destino: {$destPath}");
            return self::FAILURE;
        }

        $sourceSize = filesize($sourcePath) ?: 0;
        $this->info("Procesando en streaming: {$sourcePath} (" . $this->formatBytes($sourceSize) . ')');

        fwrite($out, "-- DigiPrenda Demo SQL Limpio (generado por php artisan demo:poblar)\n");
        fwrite($out, "-- Origen: " . basename($sourcePath) . "\n");
        fwrite($out, "-- Sin logs, sesiones, migraciones ni imágenes base64 embebidas.\n\n");
        fwrite($out, "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n");
        fwrite($out, "SET time_zone = \"+00:00\";\n");
        fwrite($out, "SET NAMES utf8mb4;\n");
        fwrite($out, "SET FOREIGN_KEY_CHECKS = 0;\n");
        fwrite($out, "SET UNIQUE_CHECKS = 0;\n\n");

        $incluidas = [];
        $omitidas = [];
        $bytesBase64Removidos = 0;

        $this->streamInserts($sourcePath, function (string $tabla, string $statement) use ($out, &$incluidas, &$omitidas, &$bytesBase64Removidos) {
            if ($this->esTablaExcluida($tabla)) {
                $omitidas[$tabla] = ($omitidas[$tabla] ?? 0) + 1;
                return;
            }

            [$limpia, $quitados] = $this->limpiarBase64($statement);
            $bytesBase64Removidos += $quitados;
            $limpia = $this->normalizarInsertIgnore($limpia, 'mysql');

            fwrite($out, "-- Tabla: {$tabla}\n");
            fwrite($out, rtrim($limpia) . "\n\n");
            $incluidas[$tabla] = ($incluidas[$tabla] ?? 0) + 1;
        });

        fwrite($out, "SET UNIQUE_CHECKS = 1;\n");
        fwrite($out, "SET FOREIGN_KEY_CHECKS = 1;\n");
        fclose($out);

        $destSize = filesize($destPath) ?: 0;
        $this->newLine();
        $this->info("Archivo limpio generado: {$destPath}");
        $this->table(
            ['Métrica', 'Valor'],
            [
                ['Tamaño original', $this->formatBytes($sourceSize)],
                ['Tamaño limpio', $this->formatBytes($destSize)],
                ['Base64 removido aprox.', $this->formatBytes($bytesBase64Removidos)],
                ['Tablas incluidas', (string) count($incluidas)],
                ['Sentencias INSERT incluidas', (string) array_sum($incluidas)],
                ['Tablas excluidas detectadas', (string) count($omitidas)],
                ['Sentencias omitidas', (string) array_sum($omitidas)],
            ]
        );

        return self::SUCCESS;
    }

    private function cargarDirectoEnBd(string $sourcePath): int
    {
        if (!$this->option('force')) {
            $ok = $this->confirm('¿Deseas poblar la base de datos configurada actualmente con los datos de este archivo SQL?', false);
            if (!$ok) {
                $this->warn('Operación cancelada por el usuario.');
                return self::SUCCESS;
            }
        }

        $driver = DB::getDriverName();
        $limpiarTablas = (bool) $this->option('limpiar-tablas');
        $tablasLimpiadas = [];
        $ejecutadas = 0;
        $omitidas = [];
        $errores = 0;

        $this->info("Cargando datos desde: {$sourcePath} (driver: {$driver})");

        if ($driver === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = OFF');
        } else {
            DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        }

        try {
            $this->streamInserts($sourcePath, function (string $tabla, string $statement) use (
                $driver,
                $limpiarTablas,
                &$tablasLimpiadas,
                &$ejecutadas,
                &$omitidas,
                &$errores
            ) {
                if ($this->esTablaExcluida($tabla)) {
                    $omitidas[$tabla] = ($omitidas[$tabla] ?? 0) + 1;
                    return;
                }

                if (!Schema::hasTable($tabla)) {
                    $omitidas[$tabla . ' (no existe)'] = ($omitidas[$tabla . ' (no existe)'] ?? 0) + 1;
                    return;
                }

                if ($limpiarTablas && !isset($tablasLimpiadas[$tabla])) {
                    DB::table($tabla)->delete();
                    $tablasLimpiadas[$tabla] = true;
                }

                [$limpia] = $this->limpiarBase64($statement);
                $limpia = $this->normalizarInsertIgnore($limpia, $driver);

                try {
                    DB::unprepared($limpia);
                    $ejecutadas++;
                } catch (\Throwable $e) {
                    $errores++;
                    $this->warn("Error en tabla '{$tabla}': " . mb_substr($e->getMessage(), 0, 180));
                }
            });
        } finally {
            if ($driver === 'sqlite') {
                DB::statement('PRAGMA foreign_keys = ON');
            } else {
                DB::statement('SET FOREIGN_KEY_CHECKS = 1');
            }
        }

        // Post-proceso: sincronizar permisos y asegurar que la demo no quede suspendida
        try {
            if (Schema::hasTable('roles')) {
                Artisan::call('permisos:sync');
            }
        } catch (\Throwable $e) {
            $this->warn('Aviso al ejecutar permisos:sync: ' . $e->getMessage());
        }

        try {
            if (Schema::hasTable('configuraciones_sistema')) {
                ConfiguracionSistema::establecer('sistema_suspendido', false, 'boolean');
            }
        } catch (\Throwable) {
        }

        $this->table(
            ['Resultado', 'Conteo'],
            [
                ['Sentencias ejecutadas', (string) $ejecutadas],
                ['Sentencias con error', (string) $errores],
                ['Tablas excluidas/omitidas', (string) count($omitidas)],
            ]
        );

        return $errores === 0 ? self::SUCCESS : self::SUCCESS;
    }

    /**
     * Lee el archivo .sql línea por línea y emite únicamente sentencias INSERT completas.
     */
    private function streamInserts(string $path, callable $onInsert): void
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return;
        }

        $capturing = false;
        $tablaActual = '';
        $buffer = '';

        while (($line = fgets($handle)) !== false) {
            if (!$capturing) {
                $trimmed = ltrim($line);
                if (preg_match('/^INSERT\s+(?:IGNORE\s+)?INTO\s+`?([a-zA-Z0-9_]+)`?\s/i', $trimmed, $m)) {
                    $tablaActual = strtolower($m[1]);
                    $buffer = $line;
                    if ($this->terminaSentencia($line)) {
                        $onInsert($tablaActual, $buffer);
                        $buffer = '';
                        $tablaActual = '';
                    } else {
                        $capturing = true;
                    }
                }
                continue;
            }

            $buffer .= $line;
            if ($this->terminaSentencia($line)) {
                $onInsert($tablaActual, $buffer);
                $capturing = false;
                $buffer = '';
                $tablaActual = '';
            }
        }

        if ($capturing && $tablaActual !== '' && trim($buffer) !== '') {
            $onInsert($tablaActual, $buffer);
        }

        fclose($handle);
    }

    private function terminaSentencia(string $line): bool
    {
        $rtrimmed = rtrim($line);
        if ($rtrimmed === '' || substr($rtrimmed, -1) !== ';') {
            return false;
        }
        return true;
    }

    private function esTablaExcluida(string $tabla): bool
    {
        return in_array(strtolower($tabla), self::EXCLUDED_TABLES, true);
    }

    /**
     * Elimina data URI de imágenes base64 incrustadas dentro de strings SQL o JSON escapados.
     *
     * @return array{0: string, 1: int}
     */
    private function limpiarBase64(string $sql): array
    {
        if (stripos($sql, 'data:image') === false || stripos($sql, ';base64,') === false) {
            return [$sql, 0];
        }

        $lenAntes = strlen($sql);
        // Soporta tanto data URI plano (data:image/jpeg;base64,...) como JSON escapado en SQL (data:image\\/jpeg;base64,\\/9j\\/...)
        $limpia = (string) preg_replace(
            '/data:image(?:\\\\+\/|\/)[a-zA-Z0-9.+-]+;base64,(?:\\\\+\/|[A-Za-z0-9+\/=])+/',
            '',
            $sql
        );

        // Si dentro de un arreglo JSON quedaron entradas vacías por las fotos removidas, normalizar a []
        $limpia = str_replace(
            ['[\"\",\"\"]', '[\"\"]', '[""]', '["",""]'],
            '[]',
            $limpia
        );
        $limpia = (string) preg_replace('/\[(?:\\\\?"\\\\?",)*\\\\?"\\\\?"\]/', '[]', $limpia);

        return [$limpia, max(0, $lenAntes - strlen($limpia))];
    }

    private function normalizarInsertIgnore(string $sql, string $driver): string
    {
        if ($driver === 'sqlite') {
            return (string) preg_replace('/^(\s*)INSERT\s+(?:IGNORE\s+)?INTO\s+/i', '$1INSERT OR IGNORE INTO ', $sql, 1);
        }

        return (string) preg_replace('/^(\s*)INSERT\s+(?:IGNORE\s+)?INTO\s+/i', '$1INSERT IGNORE INTO ', $sql, 1);
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1024 * 1024) {
            return number_format($bytes / (1024 * 1024), 2) . ' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 2) . ' KB';
        }
        return $bytes . ' B';
    }
}
