<?php

declare(strict_types=1);

namespace App\Domain\Creditos\Motor\DTOs;

use App\Domain\Creditos\Motor\ValueObjects\Decimal;

final class GastoConfig
{
    public function __construct(
        public readonly ?int $id,
        public readonly string $nombre,
        public readonly string $tipo_cobro,
        public readonly string $base_calculo,
        public readonly Decimal $valor,
        public readonly ?int $distribucion_cuotas = null,
        public readonly bool $en_cuota = true,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: isset($data['id']) ? (int) $data['id'] : null,
            nombre: (string) ($data['nombre'] ?? 'Gasto'),
            tipo_cobro: strtoupper((string) ($data['tipo_cobro'] ?? 'FIJO')),
            base_calculo: strtoupper((string) ($data['base_calculo'] ?? 'MONTO_DIVIDIDO')),
            valor: Decimal::of($data['valor'] ?? '0'),
            distribucion_cuotas: isset($data['distribucion_cuotas']) && $data['distribucion_cuotas'] !== ''
                ? max(1, (int) $data['distribucion_cuotas'])
                : null,
            en_cuota: (bool) ($data['en_cuota'] ?? true),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'nombre' => $this->nombre,
            'tipo_cobro' => $this->tipo_cobro,
            'base_calculo' => $this->base_calculo,
            'valor' => $this->valor->toString(4),
            'distribucion_cuotas' => $this->distribucion_cuotas,
            'en_cuota' => $this->en_cuota,
        ];
    }
}
