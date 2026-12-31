<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ClienteFeicPepTest extends TestCase
{
    use RefreshDatabase;

    private function crearUsuarioAutenticado(): User
    {
        $sucursal = Sucursal::create([
            'codigo' => 'SUC-FEIC',
            'nombre' => 'Sucursal FEIC',
            'direccion' => 'Zona 1',
            'telefono' => '22223333',
            'activa' => true,
        ]);

        return User::create([
            'name' => 'Admin FEIC',
            'username' => 'admin_feic_test',
            'email' => 'admin_feic@test.local',
            'password' => bcrypt('Secret123!'),
            'rol' => 'superadmin',
            'sucursal_id' => $sucursal->id,
            'activo' => true,
        ]);
    }

    public function test_crear_y_actualizar_cliente_con_pep_detallado_complementos_y_cpe(): void
    {
        Sanctum::actingAs($this->crearUsuarioAutenticado());

        $payload = [
            'nombres' => 'Maria Elena',
            'apellidos' => 'Lopez Perez',
            'dpi' => '2500123450101',
            'nit' => '12345678',
            'fecha_nacimiento' => '1990-05-15',
            'genero' => 'femenino',
            'direccion' => 'Zona 10, Ciudad de Guatemala',
            'sucursal' => 'SUC-FEIC',
            'es_cpe' => true,
            'es_pep' => true,
            'entidad' => 'Municipalidad de Guatemala',
            'puesto' => 'Directora Financiera',
            'paisEntidad' => 'Guatemala',
            'origen' => 'Trabajo actual',
            'complementos_pep' => [
                [
                    'tipo' => 'parentesco',
                    'parentesco' => 'Conyuge',
                    'primerNombre' => 'Juan',
                    'primerApellido' => 'Garcia',
                    'genero' => 'masculino',
                    'condicion' => 'nacional',
                    'entidad' => 'Congreso',
                    'puesto' => 'Diputado',
                    'pais' => 'Guatemala',
                    'estado' => 'activo',
                ],
                [
                    'tipo' => 'asociado',
                    'motivoAsociacion' => 'otros',
                    'detalleOtro' => 'Socio comercial',
                    'primerNombre' => 'Carlos',
                    'primerApellido' => 'Mendez',
                    'genero' => 'masculino',
                    'condicion' => 'nacional',
                    'entidad' => 'Ministerio de Economia',
                    'puesto' => 'Asesor',
                    'pais' => 'Guatemala',
                    'estado' => 'activo',
                ],
            ],
        ];

        $createRes = $this->postJson('/api/v1/clientes', $payload)->assertStatus(201);
        $id = $createRes->json('data.id');

        $this->assertTrue($createRes->json('data.esPep'));
        $this->assertTrue($createRes->json('data.esCpe'));
        $this->assertTrue($createRes->json('data.esCPE'));
        $this->assertSame('Directora Financiera - Municipalidad de Guatemala', $createRes->json('data.cargoPepCpe'));
        $this->assertSame('Municipalidad de Guatemala', $createRes->json('data.entidad'));
        $this->assertSame('Directora Financiera', $createRes->json('data.puesto'));
        $this->assertCount(2, $createRes->json('data.complementosPep'));

        $clienteDb = Cliente::with(['pep', 'complementosPep'])->findOrFail($id);
        $this->assertTrue($clienteDb->es_pep);
        $this->assertTrue($clienteDb->es_cpe);
        $this->assertNotNull($clienteDb->pep);
        $this->assertSame(2, $clienteDb->complementosPep->count());

        // Actualizar quitando complementos y desactivando PEP
        $updateRes = $this->putJson("/api/v1/clientes/{$id}", [
            'es_pep' => false,
            'complementos_pep' => [],
        ])->assertOk();

        $this->assertFalse($updateRes->json('data.esPep'));
        $this->assertCount(0, $updateRes->json('data.complementosPep'));
        $this->assertNull(Cliente::findOrFail($id)->pep);
    }

    public function test_crear_cliente_pep_simple_sin_detalle_preserva_compatibilidad_ive(): void
    {
        Sanctum::actingAs($this->crearUsuarioAutenticado());

        $res = $this->postJson('/api/v1/clientes', [
            'nombres' => 'Pedro',
            'apellidos' => 'Ramirez',
            'dpi' => '2500999990101',
            'fecha_nacimiento' => '1985-03-10',
            'genero' => 'masculino',
            'direccion' => 'Zona 1',
            'es_pep' => true,
            'cargo_pep_cpe' => 'Alcalde Municipal',
        ])->assertStatus(201);

        $this->assertTrue($res->json('data.esPep'));
        $this->assertSame('Alcalde Municipal', $res->json('data.cargoPepCpe'));
        $this->assertNull($res->json('data.entidad'));
    }

    public function test_descargar_feic_pdf_devuelve_pdf_valido(): void
    {
        Sanctum::actingAs($this->crearUsuarioAutenticado());

        $cliente = Cliente::create([
            'nombres' => 'Ana Sofia',
            'apellidos' => 'Castillo Morales',
            'dpi' => '2500888880101',
            'nit' => '98765432',
            'fecha_nacimiento' => '1992-07-20',
            'genero' => 'femenino',
            'direccion' => 'Zona 4, Guatemala',
            'sucursal' => 'SUC-FEIC',
            'estado' => 'activo',
            'tipo_cliente' => 'regular',
            'es_pep' => true,
            'es_cpe' => false,
            'eliminado' => false,
        ]);

        $cliente->pep()->create([
            'entidad' => 'Contraloria',
            'puesto' => 'Auditora',
            'paisEntidad' => 'Guatemala',
            'origen' => 'Trabajo actual',
        ]);
        $cliente->complementosPep()->create([
            'tipo' => 'parentesco',
            'parentesco' => 'esposo',
            'primerNombre' => 'Luis',
            'primerApellido' => 'Castro',
            'genero' => 'masculino',
            'condicion' => 'nacional',
            'entidad' => 'Congreso',
            'puesto' => 'Asesor',
            'pais' => 'Guatemala',
            'estado' => 'activo',
        ]);
        $cliente->complementosPep()->create([
            'tipo' => 'asociado',
            'motivoAsociacion' => 'otros',
            'detalleOtro' => 'Socio comercial',
            'primerNombre' => 'Mario',
            'primerApellido' => 'Pineda',
            'genero' => 'masculino',
            'condicion' => 'nacional',
            'entidad' => 'Municipalidad',
            'puesto' => 'Concejal',
            'pais' => 'Guatemala',
            'estado' => 'activo',
        ]);
        $cliente->referencias()->create([
            'nombre' => 'Elena Morales',
            'telefono' => '55551234',
            'relacion' => 'Hermana',
        ]);

        $pdfRes = $this->postJson("/api/v1/clientes/{$cliente->id}/feic/pdf");
        $pdfRes->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfRes->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdfRes->getContent());
    }

    public function test_reportes_extensos_de_clientes_en_json_pdf_y_excel(): void
    {
        Sanctum::actingAs($this->crearUsuarioAutenticado());

        Cliente::create([
            'nombres' => 'Carlos Alberto',
            'apellidos' => 'Mendez Juarez',
            'dpi' => '2500555550101',
            'nit' => '55555555',
            'fecha_nacimiento' => '1989-04-12',
            'genero' => 'masculino',
            'telefono' => '44445555',
            'direccion' => 'Zona 1',
            'sucursal' => 'SUC-FEIC',
            'estado' => 'activo',
            'tipo_cliente' => 'vip',
            'es_pep' => true,
            'es_cpe' => false,
            'eliminado' => false,
        ]);

        foreach (['directorio', 'cartera', 'mora', 'vip_ranking', 'kyc_ive', 'altas_inactivos'] as $tipo) {
            $this->getJson("/api/v1/clientes/reportes/{$tipo}/json")
                ->assertOk()
                ->assertJsonPath('success', true);
        }

        $pdfDir = $this->get('/api/v1/clientes/reportes/directorio/pdf?inline=1');
        $pdfDir->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfDir->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdfDir->getContent());

        $pdfKyc = $this->get('/api/v1/clientes/reportes/kyc_ive/pdf?inline=1');
        $pdfKyc->assertOk();
        $this->assertStringStartsWith('%PDF', $pdfKyc->getContent());

        $xlsRes = $this->get('/api/v1/clientes/reportes/cartera/excel');
        $xlsRes->assertOk();
        $this->assertStringContainsString(
            'spreadsheetml',
            (string) $xlsRes->headers->get('Content-Type')
        );
    }

    public function test_integracion_pep_vinculados_y_feic_en_cumplimiento_ive(): void
    {
        Sanctum::actingAs($this->crearUsuarioAutenticado());

        $pep = Cliente::create([
            'nombres' => 'Lucia',
            'apellidos' => 'Mendoza',
            'dpi' => '2500777770101',
            'nit' => '45678912',
            'fecha_nacimiento' => '1988-02-11',
            'genero' => 'femenino',
            'direccion' => 'Zona 15',
            'sucursal' => 'SUC-FEIC',
            'estado' => 'activo',
            'tipo_cliente' => 'regular',
            'es_pep' => true,
            'es_cpe' => false,
            'eliminado' => false,
        ]);
        $pep->pep()->create([
            'entidad' => 'Ministerio de Finanzas',
            'puesto' => 'Subdirectora',
            'paisEntidad' => 'Guatemala',
            'origen' => 'Trabajo actual',
        ]);
        $pep->complementosPep()->create([
            'tipo' => 'parentesco',
            'parentesco' => 'esposo',
            'primerNombre' => 'Jorge',
            'primerApellido' => 'Ruiz',
            'genero' => 'masculino',
            'condicion' => 'nacional',
            'entidad' => 'Congreso',
            'puesto' => 'Diputado',
            'pais' => 'Guatemala',
            'estado' => 'activo',
        ]);

        $vinculado = Cliente::create([
            'nombres' => 'Roberto',
            'apellidos' => 'Salazar',
            'dpi' => '2500666660101',
            'nit' => '32165498',
            'fecha_nacimiento' => '1986-09-05',
            'genero' => 'masculino',
            'direccion' => 'Zona 7',
            'sucursal' => 'SUC-FEIC',
            'estado' => 'activo',
            'tipo_cliente' => 'regular',
            'es_pep' => false,
            'es_cpe' => false,
            'eliminado' => false,
        ]);
        $vinculado->complementosPep()->create([
            'tipo' => 'asociado',
            'motivoAsociacion' => 'comerciales',
            'primerNombre' => 'Elena',
            'primerApellido' => 'Gomez',
            'genero' => 'femenino',
            'condicion' => 'nacional',
            'entidad' => 'Municipalidad',
            'puesto' => 'Concejal',
            'pais' => 'Guatemala',
            'estado' => 'activo',
        ]);

        // Listado completo PEP/CPE/Vinculados
        $pepCpeRes = $this->getJson('/api/v1/cumplimiento/pep-cpe/json')->assertOk();
        $this->assertGreaterThanOrEqual(2, $pepCpeRes->json('totales.total'));
        $this->assertGreaterThanOrEqual(1, $pepCpeRes->json('totales.vinculados_pep'));
        $filas = collect($pepCpeRes->json('data'))->keyBy('id');
        $this->assertSame('Ministerio de Finanzas', $filas->get($pep->id)['entidad_pep']);
        $this->assertSame('Trabajo actual', $filas->get($pep->id)['origen_riqueza']);
        $this->assertStringContainsString('Jorge', $filas->get($pep->id)['vinculos_pep']);
        $this->assertStringContainsString('Asociado PEP', $filas->get($vinculado->id)['clasificacion']);

        // Filtro VINCULADO_PEP
        $vincRes = $this->getJson('/api/v1/cumplimiento/pep-cpe/json?tipo=VINCULADO_PEP')->assertOk();
        $idsVinc = collect($vincRes->json('data'))->pluck('id')->all();
        $this->assertContains($pep->id, $idsVinc);
        $this->assertContains($vinculado->id, $idsVinc);

        // KYC incluye etiquetas IVE
        $kycRes = $this->getJson('/api/v1/cumplimiento/reportes/kyc-clientes')->assertOk();
        $kycClientes = collect($kycRes->json('data.clientes'))->keyBy('id');
        $this->assertContains('PEP', $kycClientes->get($pep->id)['etiquetas_ive']);
        $this->assertContains('Parentesco PEP', $kycClientes->get($pep->id)['etiquetas_ive']);
        $this->assertContains('Asociado PEP', $kycClientes->get($vinculado->id)['etiquetas_ive']);

        // Endpoint FEIC desde Cumplimiento devuelve PDF válido inline
        $feicRes = $this->get("/api/v1/cumplimiento/clientes/{$pep->id}/feic/pdf?inline=1");
        $feicRes->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $feicRes->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $feicRes->getContent());
    }
}
