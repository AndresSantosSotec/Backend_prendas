<?php

namespace App\Services\Operativos;

use App\Models\ConfiguracionSistema;
use App\Models\Operativos\BiometriaVerificacionLog;
use App\Models\Operativos\ClienteBiometria;
use App\Services\AuditoriaService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;

class BiometriaService
{
    public function estado(): array
    {
        return [
            'habilitada' => ConfiguracionSistema::biometriaHabilitada(),
            'umbral_alto_valor' => (float) ConfiguracionSistema::obtener('biometria_umbral_alto_valor', 5000),
            'lector_url' => (string) ConfiguracionSistema::obtener('biometria_lector_url', 'http://127.0.0.1:18420'),
        ];
    }

    public function configurar(bool $habilitada, ?float $umbral = null, ?string $lectorUrl = null): array
    {
        ConfiguracionSistema::establecer('biometria_habilitada', $habilitada, 'boolean');
        if ($umbral !== null) {
            ConfiguracionSistema::establecer('biometria_umbral_alto_valor', max(0, $umbral), 'float');
        }
        if ($lectorUrl !== null && trim($lectorUrl) !== '') {
            ConfiguracionSistema::establecer('biometria_lector_url', trim($lectorUrl), 'string');
        }

        $estado = $this->estado();
        AuditoriaService::log(
            modulo: 'seguridad',
            accion: 'configurar_biometria',
            tabla: 'configuraciones_sistema',
            datosNuevos: $estado,
            descripcion: 'Configuración biométrica actualizada (' . ($habilitada ? 'habilitada' : 'deshabilitada') . ')'
        );

        return $estado;
    }

    public function listarPorCliente(int $clienteId)
    {
        return ClienteBiometria::where('cliente_id', $clienteId)
            ->where('activo', true)
            ->orderByDesc('created_at')
            ->get();
    }

    public function enrolar(array $data, ?int $userId = null): ClienteBiometria
    {
        if (!ConfiguracionSistema::biometriaHabilitada()) {
            throw new InvalidArgumentException('El módulo de verificación biométrica está deshabilitado en configuraciones del sistema.');
        }

        $clienteId = (int) $data['cliente_id'];
        $dedo = trim((string) ($data['dedo'] ?? 'indice_derecho'));
        $rawTemplate = trim((string) ($data['template'] ?? ''));

        if ($rawTemplate === '') {
            throw new InvalidArgumentException('El template biométrico es requerido.');
        }

        $hash = hash('sha256', $rawTemplate);

        // Desactivar enrolamientos previos del mismo dedo para este cliente
        ClienteBiometria::where('cliente_id', $clienteId)
            ->where('dedo', $dedo)
            ->where('activo', true)
            ->update(['activo' => false]);

        $bio = ClienteBiometria::create([
            'cliente_id' => $clienteId,
            'dedo' => $dedo,
            'template_hash' => $hash,
            'template_cifrado' => Crypt::encryptString($rawTemplate),
            'algoritmo' => 'SHA256_TEMPLATE',
            'dispositivo' => $data['dispositivo'] ?? 'lector_local',
            'registrado_por' => $userId ?? Auth::id(),
            'activo' => true,
        ]);

        AuditoriaService::log(
            modulo: 'seguridad',
            accion: 'enrolar_biometria',
            tabla: 'cliente_biometrias',
            registroId: (string) $bio->id,
            datosNuevos: ['cliente_id' => $clienteId, 'dedo' => $dedo],
            descripcion: "Huella enrolada para cliente #{$clienteId} ({$dedo})"
        );

        return $bio;
    }

    public function verificar(array $data, ?int $userId = null): array
    {
        $clienteId = (int) $data['cliente_id'];
        $creditoId = !empty($data['credito_prendario_id']) ? (int) $data['credito_prendario_id'] : null;
        $contexto = trim((string) ($data['contexto'] ?? 'empeno_alto_valor'));

        if (!ConfiguracionSistema::biometriaHabilitada()) {
            return [
                'verificada' => true,
                'omitida' => true,
                'mensaje' => 'Biometría deshabilitada — verificación omitida.',
            ];
        }

        $rawTemplate = trim((string) ($data['template'] ?? ''));
        if ($rawTemplate === '') {
            throw new InvalidArgumentException('El template biométrico para verificación es requerido.');
        }

        $hashIngresado = hash('sha256', $rawTemplate);
        $enroladas = ClienteBiometria::where('cliente_id', $clienteId)
            ->where('activo', true)
            ->get();

        if ($enroladas->isEmpty()) {
            BiometriaVerificacionLog::create([
                'cliente_id' => $clienteId,
                'credito_prendario_id' => $creditoId,
                'contexto' => $contexto,
                'resultado' => 'SIN_ENROLAR',
                'score' => 0,
                'usuario_id' => $userId ?? Auth::id(),
                'sucursal_id' => Auth::user()?->sucursal_id,
                'dispositivo' => $data['dispositivo'] ?? 'lector_local',
                'observaciones' => 'Cliente no tiene huellas registradas.',
            ]);

            return [
                'verificada' => false,
                'omitida' => false,
                'resultado' => 'SIN_ENROLAR',
                'mensaje' => 'El cliente no tiene huellas enroladas en el sistema.',
            ];
        }

        $coincidencia = null;
        foreach ($enroladas as $bio) {
            if (hash_equals($bio->template_hash, $hashIngresado)) {
                $coincidencia = $bio;
                break;
            }
        }

        if ($coincidencia) {
            $coincidencia->ultima_verificacion_en = now();
            $coincidencia->save();
        }

        $resultado = $coincidencia ? 'COINCIDE' : 'NO_COINCIDE';
        $score = $coincidencia ? 100.00 : 0.00;

        BiometriaVerificacionLog::create([
            'cliente_id' => $clienteId,
            'credito_prendario_id' => $creditoId,
            'contexto' => $contexto,
            'resultado' => $resultado,
            'score' => $score,
            'usuario_id' => $userId ?? Auth::id(),
            'sucursal_id' => Auth::user()?->sucursal_id,
            'dispositivo' => $data['dispositivo'] ?? 'lector_local',
            'observaciones' => $coincidencia ? "Dedo verificado: {$coincidencia->dedo}" : 'La huella no coincide.',
        ]);

        return [
            'verificada' => (bool) $coincidencia,
            'omitida' => false,
            'resultado' => $resultado,
            'dedo' => $coincidencia?->dedo,
            'score' => $score,
            'mensaje' => $coincidencia ? 'Identidad biométrica verificada correctamente.' : 'La huella no coincide con los registros del cliente.',
        ];
    }
}
