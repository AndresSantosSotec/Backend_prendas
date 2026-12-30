<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConfiguracionSistema extends Model
{
    protected $table = 'configuraciones_sistema';

    protected $fillable = [
        'clave',
        'valor',
        'tipo',
        'grupo',
        'descripcion',
        'editable_por_usuario',
    ];

    protected $casts = [
        'editable_por_usuario' => 'boolean',
    ];

    /**
     * Obtiene el valor casteado según el tipo declarado.
     */
    public function getValorCasteadoAttribute(): mixed
    {
        // Si el valor parece booleano aunque el tipo esté mal (ej. 'string'),
        // castear como bool para evitar (bool)'false' === true en consumidores.
        if (is_string($this->valor) && in_array(strtolower(trim($this->valor)), ['true', 'false', '1', '0', 'yes', 'no', 'on', 'off'], true)) {
            if ($this->tipo === 'boolean' || $this->tipo === 'string') {
                $bool = filter_var($this->valor, FILTER_VALIDATE_BOOLEAN);
                if ($this->tipo === 'boolean') {
                    return $bool;
                }
                // tipo string con true/false: devolver bool real para flags
                if (in_array(strtolower(trim($this->valor)), ['true', 'false'], true)) {
                    return $bool;
                }
            }
        }

        return match ($this->tipo) {
            'boolean' => filter_var($this->valor, FILTER_VALIDATE_BOOLEAN),
            'integer' => (int) $this->valor,
            'float'   => (float) $this->valor,
            'json'    => json_decode($this->valor, true),
            default   => $this->valor,
        };
    }

    /**
     * Obtiene el valor de una clave de configuración.
     * Si no existe la clave, retorna $default.
     */
    public static function obtener(string $clave, mixed $default = null): mixed
    {
        $config = static::where('clave', $clave)->first();

        if (!$config) {
            return $default;
        }

        return $config->valor_casteado;
    }

    /**
     * Establece el valor de una clave de configuración.
     * Crea la entrada si no existe.
     */
    public static function establecer(string $clave, mixed $valor, string $tipo = 'string'): static
    {
        $valorString = is_bool($valor) ? ($valor ? 'true' : 'false') : (string) $valor;

        return static::updateOrCreate(
            ['clave' => $clave],
            ['valor' => $valorString, 'tipo' => $tipo]
        );
    }

    /**
     * Verifica si la integración Caja-Bóveda está activa.
     */
    public static function integracionCajaBovedaActiva(): bool
    {
        return (bool) static::obtener('cash_vault_integration_enabled', false);
    }

    /**
     * Activa o desactiva la integración Caja-Bóveda.
     */
    public static function setIntegracionCajaBoveda(bool $activa): void
    {
        static::establecer('cash_vault_integration_enabled', $activa, 'boolean');
    }

    /**
     * Verifica si la verificación biométrica / huella digital está habilitada.
     */
    public static function biometriaHabilitada(): bool
    {
        return (bool) static::obtener('biometria_habilitada', false);
    }

    /**
     * Activa o desactiva la verificación biométrica.
     */
    public static function setBiometriaHabilitada(bool $activa): void
    {
        static::establecer('biometria_habilitada', $activa, 'boolean');
    }

    /**
     * Verifica si el Motor Universal de Créditos (universal_v1) está habilitado globalmente.
     */
    public static function motorUniversalHabilitado(): bool
    {
        return (bool) static::obtener('creditos_motor_universal_habilitado', false);
    }

    /**
     * Verifica si el desglose de IVA (1.12) sobre intereses y mora está activo.
     */
    public static function ivaInteresesMoraActivo(): bool
    {
        return (bool) static::obtener('creditos_iva_intereses_mora', false);
    }

    /**
     * Verifica si la validación estricta anti-sobrepago está activa.
     */
    public static function validarAntisobrepagoEstricto(): bool
    {
        return (bool) static::obtener('creditos_validar_antisobrepago_estricto', false);
    }

    /**
     * Verifica si el calendario laboral y feriados está activo globalmente.
     */
    public static function calendarioFeriadosActivo(): bool
    {
        return (bool) static::obtener('creditos_calendario_feriados_activo', false);
    }
}
