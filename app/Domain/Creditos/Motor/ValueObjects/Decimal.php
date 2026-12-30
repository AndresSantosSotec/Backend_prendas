<?php

declare(strict_types=1);

namespace App\Domain\Creditos\Motor\ValueObjects;

use InvalidArgumentException;

/**
 * Value Object inmutable de aritmética decimal exacta respaldado por ext-bcmath.
 * Prohibido operar con float binario dentro de fórmulas financieras.
 */
final class Decimal
{
    public const INTERNAL_SCALE = 8;
    public const ROUND_HALF_UP = 'HALF_UP';
    public const ROUND_HALF_EVEN = 'HALF_EVEN';

    private readonly string $value;

    private function __construct(string $normalized)
    {
        $this->value = $normalized;
    }

    public static function of(string|int|float|self $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        if (is_int($value)) {
            return new self(self::normalize((string) $value));
        }

        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new InvalidArgumentException('No se permiten valores NaN o infinitos en Decimal.');
            }
            // Conversión determinística evitando notación científica
            $formatted = number_format($value, self::INTERNAL_SCALE, '.', '');
            return new self(self::normalize($formatted));
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Cadena vacía no válida para Decimal.');
        }

        // Expandir notación científica si aplica (ej. 1e-6)
        if (stripos($trimmed, 'e') !== false) {
            if (!is_numeric($trimmed)) {
                throw new InvalidArgumentException("Valor decimal no válido: {$value}");
            }
            $trimmed = self::expandScientific($trimmed);
        }

        if (!preg_match('/^[+-]?\d+(\.\d+)?$/', $trimmed)) {
            throw new InvalidArgumentException("Valor decimal no válido: {$value}");
        }

        return new self(self::normalize($trimmed));
    }

    public static function zero(): self
    {
        return new self('0.' . str_repeat('0', self::INTERNAL_SCALE));
    }

    public static function one(): self
    {
        return new self('1.' . str_repeat('0', self::INTERNAL_SCALE));
    }

    public function add(self|string|int|float $other): self
    {
        $b = self::of($other);
        return new self(bcadd($this->value, $b->value, self::INTERNAL_SCALE));
    }

    public function sub(self|string|int|float $other): self
    {
        $b = self::of($other);
        return new self(bcsub($this->value, $b->value, self::INTERNAL_SCALE));
    }

    public function mul(self|string|int|float $other): self
    {
        $b = self::of($other);
        // Calcular con escala extendida y redondear HALF_UP a escala interna para evitar truncamiento prematuro
        $raw = bcmul($this->value, $b->value, self::INTERNAL_SCALE * 2);
        return self::roundString($raw, self::INTERNAL_SCALE, self::ROUND_HALF_UP);
    }

    public function div(self|string|int|float $other, int $scale = self::INTERNAL_SCALE): self
    {
        $b = self::of($other);
        if ($b->isZero()) {
            throw new InvalidArgumentException('División por cero en Decimal.');
        }

        $calcScale = max($scale, self::INTERNAL_SCALE) + 4;
        $raw = bcdiv($this->value, $b->value, $calcScale);
        return self::roundString($raw, self::INTERNAL_SCALE, self::ROUND_HALF_UP);
    }

    public function pow(int $exponent): self
    {
        if ($exponent === 0) {
            return self::one();
        }

        $negative = $exponent < 0;
        $exp = abs($exponent);

        $result = self::one();
        $base = $this;

        while ($exp > 0) {
            if (($exp & 1) === 1) {
                $result = $result->mul($base);
            }
            $exp >>= 1;
            if ($exp > 0) {
                $base = $base->mul($base);
            }
        }

        return $negative ? self::one()->div($result) : $result;
    }

    public function negate(): self
    {
        if ($this->isZero()) {
            return self::zero();
        }
        return str_starts_with($this->value, '-')
            ? new self(substr($this->value, 1))
            : new self('-' . $this->value);
    }

    public function abs(): self
    {
        return $this->isNegative() ? $this->negate() : $this;
    }

    public function min(self|string|int|float $other): self
    {
        $b = self::of($other);
        return $this->lte($b) ? $this : $b;
    }

    public function max(self|string|int|float $other): self
    {
        $b = self::of($other);
        return $this->gte($b) ? $this : $b;
    }

    public function cmp(self|string|int|float $other): int
    {
        $b = self::of($other);
        return bccomp($this->value, $b->value, self::INTERNAL_SCALE);
    }

    public function eq(self|string|int|float $other): bool
    {
        return $this->cmp($other) === 0;
    }

    public function gt(self|string|int|float $other): bool
    {
        return $this->cmp($other) > 0;
    }

    public function gte(self|string|int|float $other): bool
    {
        return $this->cmp($other) >= 0;
    }

    public function lt(self|string|int|float $other): bool
    {
        return $this->cmp($other) < 0;
    }

    public function lte(self|string|int|float $other): bool
    {
        return $this->cmp($other) <= 0;
    }

    public function isZero(): bool
    {
        return bccomp($this->value, '0', self::INTERNAL_SCALE) === 0;
    }

    public function isPositive(): bool
    {
        return bccomp($this->value, '0', self::INTERNAL_SCALE) > 0;
    }

    public function isNegative(): bool
    {
        return bccomp($this->value, '0', self::INTERNAL_SCALE) < 0;
    }

    public function round(int $scale = 2, string $mode = self::ROUND_HALF_UP): self
    {
        if ($scale < 0) {
            throw new InvalidArgumentException('La escala de redondeo no puede ser negativa.');
        }

        return self::roundString($this->value, $scale, $mode);
    }

    /**
     * Redondea al múltiplo comercial más cercano (ej. 0.01, 0.10, 0.50, 1.00) sin float binario.
     */
    public function roundToStep(self $step, string $mode = self::ROUND_HALF_UP): self
    {
        if (!$step->isPositive()) {
            throw new InvalidArgumentException('El paso de redondeo debe ser positivo.');
        }

        $quotient = $this->div($step);
        $roundedInt = $quotient->round(0, $mode);
        return $roundedInt->mul($step)->round(2, self::ROUND_HALF_UP);
    }

    public function toString(int $scale = 2): string
    {
        $rounded = $this->round($scale, self::ROUND_HALF_UP);
        return bcadd($rounded->value, '0', $scale);
    }

    public function raw(): string
    {
        return $this->value;
    }

    public function toFloat(): float
    {
        return (float) $this->value;
    }

    public function __toString(): string
    {
        return $this->toString(2);
    }

    private static function normalize(string $numeric): string
    {
        $negative = false;
        if (str_starts_with($numeric, '-')) {
            $negative = true;
            $numeric = substr($numeric, 1);
        } elseif (str_starts_with($numeric, '+')) {
            $numeric = substr($numeric, 1);
        }

        if (!str_contains($numeric, '.')) {
            $numeric .= '.' . str_repeat('0', self::INTERNAL_SCALE);
        } else {
            [$intPart, $fracPart] = explode('.', $numeric, 2);
            $intPart = ltrim($intPart, '0');
            if ($intPart === '') {
                $intPart = '0';
            }
            if (strlen($fracPart) > self::INTERNAL_SCALE) {
                $rounded = self::roundString(($negative ? '-' : '') . $intPart . '.' . $fracPart, self::INTERNAL_SCALE, self::ROUND_HALF_UP);
                return $rounded->value;
            }
            $fracPart = str_pad($fracPart, self::INTERNAL_SCALE, '0');
            $numeric = $intPart . '.' . $fracPart;
        }

        $normalized = ($negative ? '-' : '') . $numeric;
        if (bccomp($normalized, '0', self::INTERNAL_SCALE) === 0) {
            return '0.' . str_repeat('0', self::INTERNAL_SCALE);
        }

        return $normalized;
    }

    private static function roundString(string $raw, int $scale, string $mode): self
    {
        if (!in_array($mode, [self::ROUND_HALF_UP, self::ROUND_HALF_EVEN], true)) {
            throw new InvalidArgumentException("Modo de redondeo no soportado: {$mode}");
        }

        $negative = str_starts_with($raw, '-');
        $absRaw = $negative ? substr($raw, 1) : $raw;

        if (!str_contains($absRaw, '.')) {
            $intPart = ltrim($absRaw, '0');
            $intPart = $intPart === '' ? '0' : $intPart;
            $result = $intPart . '.' . str_repeat('0', self::INTERNAL_SCALE);
            return new self(($negative && bccomp($result, '0', self::INTERNAL_SCALE) !== 0 ? '-' : '') . $result);
        }

        [$intPart, $fracPart] = explode('.', $absRaw, 2);
        $intPart = ltrim($intPart, '0');
        $intPart = $intPart === '' ? '0' : $intPart;

        if (strlen($fracPart) <= $scale) {
            $padded = str_pad($fracPart, self::INTERNAL_SCALE, '0');
            $result = $intPart . '.' . $padded;
            return new self(($negative && bccomp($result, '0', self::INTERNAL_SCALE) !== 0 ? '-' : '') . $result);
        }

        $keepFrac = substr($fracPart, 0, $scale);
        $nextDigit = (int) $fracPart[$scale];
        $rest = substr($fracPart, $scale + 1);
        $hasNonZeroRest = preg_match('/[1-9]/', $rest) === 1;

        $shouldIncrement = false;
        if ($nextDigit > 5) {
            $shouldIncrement = true;
        } elseif ($nextDigit === 5) {
            if ($hasNonZeroRest || $mode === self::ROUND_HALF_UP) {
                $shouldIncrement = true;
            } else {
                // HALF_EVEN: redondear al par más cercano cuando es exactamente .5
                $lastKeptDigit = $scale > 0
                    ? (int) substr($keepFrac, -1)
                    : (int) substr($intPart, -1);
                $shouldIncrement = ($lastKeptDigit % 2) === 1;
            }
        }

        $truncated = $scale > 0 ? "{$intPart}.{$keepFrac}" : $intPart;
        if ($shouldIncrement) {
            $increment = $scale > 0
                ? '0.' . str_repeat('0', $scale - 1) . '1'
                : '1';
            $roundedAbs = bcadd($truncated, $increment, $scale);
        } else {
            $roundedAbs = bcadd($truncated, '0', $scale);
        }

        if ($scale < self::INTERNAL_SCALE) {
            if ($scale === 0) {
                $roundedAbs .= '.' . str_repeat('0', self::INTERNAL_SCALE);
            } else {
                $roundedAbs = bcadd($roundedAbs, '0', self::INTERNAL_SCALE);
            }
        } elseif ($scale > self::INTERNAL_SCALE) {
            $roundedAbs = bcadd($roundedAbs, '0', self::INTERNAL_SCALE);
        }

        if (bccomp($roundedAbs, '0', self::INTERNAL_SCALE) === 0) {
            return self::zero();
        }

        return new self(($negative ? '-' : '') . $roundedAbs);
    }

    private static function expandScientific(string $sci): string
    {
        $parts = preg_split('/[eE]/', $sci);
        $mantissa = $parts[0];
        $exponent = (int) $parts[1];

        $negative = false;
        if (str_starts_with($mantissa, '-')) {
            $negative = true;
            $mantissa = substr($mantissa, 1);
        } elseif (str_starts_with($mantissa, '+')) {
            $mantissa = substr($mantissa, 1);
        }

        $dotPos = strpos($mantissa, '.');
        $digits = str_replace('.', '', $mantissa);
        $fracLen = $dotPos === false ? 0 : (strlen($mantissa) - $dotPos - 1);
        $shift = $exponent - $fracLen;

        if ($shift >= 0) {
            $expanded = $digits . str_repeat('0', $shift);
        } else {
            $pos = strlen($digits) + $shift;
            if ($pos <= 0) {
                $expanded = '0.' . str_repeat('0', abs($pos)) . $digits;
            } else {
                $expanded = substr($digits, 0, $pos) . '.' . substr($digits, $pos);
            }
        }

        return ($negative ? '-' : '') . $expanded;
    }
}
