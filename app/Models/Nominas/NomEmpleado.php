<?php

namespace App\Models\Nominas;

use App\Models\Sucursal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NomEmpleado extends Model
{
    protected $table = 'nom_empleados';

    protected $fillable = [
        'codigo_empleado', 'cliente_id', 'nombres', 'apellidos', 'dpi', 'nit', 'numero_igss',
        'genero', 'puesto', 'departamento_id', 'frecuencia_pago_id', 'sucursal_id',
        'jornada', 'regimen_igss', 'salario_base', 'bonificacion_incentivo',
        'dias_vacaciones_contrato', 'anticipo_modo', 'anticipo_valor',
        'banco_nombre', 'cuenta_bancaria', 'cuenta_ahorro',
        'telefono', 'email', 'direccion', 'fecha_nacimiento',
        'fecha_ingreso', 'fecha_baja', 'motivo_baja', 'contratacion_actual_id',
        'tiene_igss', 'tiene_irtra', 'tiene_intecap', 'tiene_aguinaldo', 'tiene_bono14', 'tiene_vacaciones',
        'estado', 'es_pep', 'es_directivo', 'activo',
    ];

    protected $casts = [
        'salario_base' => 'decimal:2',
        'bonificacion_incentivo' => 'decimal:2',
        'anticipo_valor' => 'decimal:2',
        'dias_vacaciones_contrato' => 'integer',
        'fecha_nacimiento' => 'date:Y-m-d',
        'fecha_ingreso' => 'date:Y-m-d',
        'fecha_baja' => 'date:Y-m-d',
        'tiene_igss' => 'boolean',
        'tiene_irtra' => 'boolean',
        'tiene_intecap' => 'boolean',
        'tiene_aguinaldo' => 'boolean',
        'tiene_bono14' => 'boolean',
        'tiene_vacaciones' => 'boolean',
        'es_pep' => 'boolean',
        'es_directivo' => 'boolean',
        'activo' => 'boolean',
    ];

    public function departamento(): BelongsTo
    {
        return $this->belongsTo(NomDepartamento::class, 'departamento_id');
    }

    public function frecuenciaPago(): BelongsTo
    {
        return $this->belongsTo(NomFrecuenciaPago::class, 'frecuencia_pago_id');
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function historialSalarios(): HasMany
    {
        return $this->hasMany(NomHistorialSalario::class, 'empleado_id')->orderByDesc('fecha_vigencia');
    }

    public function incidencias(): HasMany
    {
        return $this->hasMany(NomIncidencia::class, 'empleado_id');
    }

    public function descuentosRecurrentes(): HasMany
    {
        return $this->hasMany(NomDescuentoRecurrente::class, 'empleado_id');
    }

    public function prestamos(): HasMany
    {
        return $this->hasMany(NomPrestamoInterno::class, 'empleado_id');
    }

    public function contratos(): HasMany
    {
        return $this->hasMany(NomContrato::class, 'empleado_id')->orderByDesc('numero_ciclo');
    }

    public function contratoActual(): BelongsTo
    {
        return $this->belongsTo(NomContrato::class, 'contratacion_actual_id');
    }

    public function vacaciones(): HasMany
    {
        return $this->hasMany(NomVacacion::class, 'empleado_id')->orderByDesc('ciclo_inicio');
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(NomPago::class, 'empleado_id')->orderByDesc('fecha_pago');
    }

    public function excepciones(): HasMany
    {
        return $this->hasMany(NomExcepcion::class, 'empleado_id');
    }

    public function getNombreCompletoAttribute(): string
    {
        return trim("{$this->nombres} {$this->apellidos}");
    }
}
