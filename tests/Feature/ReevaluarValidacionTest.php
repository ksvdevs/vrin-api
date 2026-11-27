<?php

namespace Tests\Feature;

use App\Models\Expediente;
use App\Models\Rol;
use App\Models\Usuario;
use App\Services\ExpedienteWorkflow;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReevaluarValidacionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        DB::unprepared(<<<'SQL'
            CREATE TABLE expedientes (id INTEGER PRIMARY KEY, estado TEXT, etapa_actual INTEGER,
                documentos_completos INTEGER, cerrado_at TEXT, updated_at TEXT, deleted_at TEXT);
            CREATE TABLE validaciones_calidad (expediente_id INTEGER PRIMARY KEY, resultado TEXT, opinion_tipo TEXT,
                checklist TEXT, editorial_revista TEXT, etapa_revision TEXT, observacion TEXT, validado_por INTEGER, validado_at TEXT);
            CREATE TABLE observaciones (id INTEGER PRIMARY KEY AUTOINCREMENT, expediente_id INTEGER,
                etapa INTEGER, origen TEXT, texto TEXT, resuelta_at TEXT, creada_por INTEGER, created_at TEXT);
            CREATE TABLE cartas_vrin (expediente_id INTEGER PRIMARY KEY);
            CREATE TABLE cartas_opinion_tecnica (id INTEGER PRIMARY KEY AUTOINCREMENT, expediente_id INTEGER, tipo TEXT, codigo TEXT, es_vigente INTEGER DEFAULT 1, updated_at TEXT);
            CREATE TABLE documentos_generados (id INTEGER PRIMARY KEY AUTOINCREMENT, expediente_id INTEGER, tipo TEXT, es_vigente INTEGER DEFAULT 1);
            CREATE TABLE auditoria (id INTEGER PRIMARY KEY AUTOINCREMENT, expediente_id INTEGER,
                usuario_id INTEGER, accion TEXT, entidad TEXT, entidad_id INTEGER,
                antes TEXT, despues TEXT, ip TEXT, created_at TEXT);
            SQL);
        DB::table('expedientes')->insert([
            ['id' => 1, 'estado' => 'NO_CUMPLE', 'etapa_actual' => 1, 'documentos_completos' => 1],
            ['id' => 2, 'estado' => 'VALIDADO_CALIDAD', 'etapa_actual' => 1, 'documentos_completos' => 1],
            ['id' => 3, 'estado' => 'EN_ESPERA_OPP', 'etapa_actual' => 2, 'documentos_completos' => 1],
            ['id' => 4, 'estado' => 'EN_REVISION_CALIDAD', 'etapa_actual' => 1, 'documentos_completos' => 1],
        ]);
        foreach ([1 => 'NO_CUMPLE', 2 => 'CUMPLE', 3 => 'CUMPLE'] as $id => $resultado) {
            DB::table('validaciones_calidad')->insert([
                'expediente_id' => $id,
                'resultado' => $resultado,
                'checklist' => json_encode(['carta_aceptacion' => $resultado === 'CUMPLE']),
                'observacion' => $resultado === 'NO_CUMPLE' ? 'Falta carta de aceptación' : null,
                'validado_por' => 9,
                'validado_at' => '2026-10-09 09:00:00',
            ]);
        }
        DB::table('observaciones')->insert([
            'expediente_id' => 1, 'etapa' => 1, 'origen' => 'CALIDAD',
            'texto' => 'Falta carta de aceptación', 'creada_por' => 9,
        ]);
        $this->actingAs($this->usuario(2, 'Calidad'));
    }

    public function test_calidad_corrige_no_cumple_a_cumple_y_conserva_la_decision_anterior_en_auditoria(): void
    {
        $this->postJson('/api/expedientes/1/validacion', [
            'resultado' => 'CUMPLE',
            'checklist' => [
                'revista_indexada' => 'cumple',
                'alcance_reglamento' => 'cumple',
                'afiliacion_universidad' => 'cumple',
                'carta_aceptacion' => 'aceptada',
                'declaracion_jurada' => 'verificada',
            ],
            'observacion' => 'Sí cumple con el Anexo 2.',
        ])->assertOk()->assertJsonPath('estado', 'VALIDADO_CALIDAD');

        $this->assertDatabaseHas('validaciones_calidad', ['expediente_id' => 1, 'resultado' => 'CUMPLE']);
        $this->assertDatabaseHas('validaciones_calidad', ['expediente_id' => 1, 'observacion' => 'Sí cumple con el Anexo 2.']);
        $this->assertNotNull(DB::table('observaciones')->where('expediente_id', 1)->value('resuelta_at'));
        $this->assertSame(1, DB::table('auditoria')->where('accion', 'expediente.validacion_calidad')->count());
        $auditoria = DB::table('auditoria')->where('accion', 'expediente.validacion_calidad')->first();
        $this->assertSame('NO_CUMPLE', json_decode($auditoria->antes, true)['resultado']);
        $this->assertArrayNotHasKey('motivo_correccion', json_decode($auditoria->despues, true));
    }

    public function test_reevaluar_despues_de_carta_calidad_conserva_historial_y_deja_sin_carta_vigente(): void
    {
        DB::table('cartas_opinion_tecnica')->insert([
            'expediente_id' => 1, 'tipo' => 'DESFAVORABLE', 'codigo' => '051-2026-CALIDAD',
        ]);
        DB::table('documentos_generados')->insert([
            'expediente_id' => 1, 'tipo' => 'OPINION_TECNICA',
        ]);

        $this->postJson('/api/expedientes/1/validacion', $this->datosValidacion('El docente presentó la carta de aceptación faltante.'))
            ->assertOk()->assertJsonPath('estado', 'VALIDADO_CALIDAD');

        $this->assertDatabaseHas('cartas_opinion_tecnica', [
            'expediente_id' => 1, 'codigo' => '051-2026-CALIDAD', 'es_vigente' => 0,
        ]);
        $this->assertDatabaseHas('documentos_generados', [
            'expediente_id' => 1, 'tipo' => 'OPINION_TECNICA', 'es_vigente' => 0,
        ]);
        $this->assertNull(Expediente::findOrFail(1)->opinionTecnica);
        $this->assertDatabaseHas('validaciones_calidad', [
            'expediente_id' => 1, 'opinion_tipo' => 'FAVORABLE', 'observacion' => 'El docente presentó la carta de aceptación faltante.',
        ]);
    }

    public function test_calidad_corrige_cumple_a_no_cumple_y_registra_la_nueva_observacion(): void
    {
        $this->postJson('/api/expedientes/2/validacion', [
            'resultado' => 'NO_CUMPLE',
            'checklist' => [
                'revista_indexada' => 'cumple',
                'alcance_reglamento' => 'cumple',
                'afiliacion_universidad' => 'no_cumple',
                'carta_aceptacion' => 'aceptada',
                'declaracion_jurada' => 'verificada',
            ],
            'observacion' => 'El artículo no declara afiliación a la universidad.',
        ])->assertOk()->assertJsonPath('estado', 'NO_CUMPLE');

        $this->assertDatabaseHas('validaciones_calidad', ['expediente_id' => 2, 'resultado' => 'NO_CUMPLE']);
        $this->assertSame(1, DB::table('observaciones')->where('expediente_id', 2)->whereNull('resuelta_at')->count());
    }

    public function test_la_observacion_se_actualiza_en_cada_reevaluacion(): void
    {
        $primera = $this->datosValidacion('Se corrigió la revisión de la carta de aceptación.');
        $this->postJson('/api/expedientes/1/validacion', $primera)
            ->assertOk()->assertJsonPath('estado', 'VALIDADO_CALIDAD');
        $this->assertDatabaseHas('validaciones_calidad', [
            'expediente_id' => 1, 'resultado' => 'CUMPLE', 'observacion' => 'Se corrigió la revisión de la carta de aceptación.',
        ]);

        $segunda = $this->datosValidacion('Se corrigió nuevamente la revisión de afiliación.');
        $segunda['resultado'] = 'NO_CUMPLE';
        $segunda['checklist']['afiliacion_universidad'] = 'no_cumple';
        $segunda['observacion'] = 'Falta acreditar la afiliación.';
        $this->postJson('/api/expedientes/1/validacion', $segunda)
            ->assertOk()->assertJsonPath('estado', 'NO_CUMPLE');

        $this->assertDatabaseHas('validaciones_calidad', [
            'expediente_id' => 1, 'resultado' => 'NO_CUMPLE', 'observacion' => 'Falta acreditar la afiliación.',
        ]);
    }

    public function test_exige_calidad_y_ausencia_de_carta(): void
    {
        $this->actingAs($this->usuario(1, 'Administrador General'));
        $this->postJson('/api/expedientes/1/validacion', $this->datosValidacion('Se corrigió la evaluación anterior.'))
            ->assertForbidden();

        $this->actingAs($this->usuario(2, 'Calidad'));
        $this->postJson('/api/expedientes/1/validacion', $this->datosValidacion())
            ->assertOk()->assertJsonPath('estado', 'VALIDADO_CALIDAD');
        $this->postJson('/api/expedientes/3/validacion', $this->datosValidacion('Se corrigió la evaluación anterior.'))
            ->assertStatus(409);

        DB::table('cartas_vrin')->insert(['expediente_id' => 2]);
        $this->postJson('/api/expedientes/2/validacion', $this->datosValidacion('Se corrigió la evaluación anterior.'))
            ->assertStatus(409);
        $this->assertDatabaseHas('expedientes', ['id' => 2, 'estado' => 'VALIDADO_CALIDAD']);

        DB::table('cartas_vrin')->delete();
        DB::table('documentos_generados')->insert(['expediente_id' => 2, 'tipo' => 'CARTA_VRIN']);
        $this->postJson('/api/expedientes/2/validacion', $this->datosValidacion('Se corrigió la evaluación anterior.'))
            ->assertStatus(409);
    }

    public function test_la_primera_validacion_no_requiere_motivo_de_correccion(): void
    {
        $this->postJson('/api/expedientes/4/validacion', $this->datosValidacion())
            ->assertOk()->assertJsonPath('estado', 'VALIDADO_CALIDAD');
    }

    public function test_los_cinco_requisitos_y_la_editorial_se_guardan_y_los_pendientes_no_se_aprueban(): void
    {
        $datos = [
            'resultado' => 'CUMPLE',
            'editorial_revista' => 'Elsevier',
            'checklist' => [
                'revista_indexada' => 'cumple',
                'alcance_reglamento' => 'cumple',
                'afiliacion_universidad' => 'cumple',
                'carta_aceptacion' => 'aceptada',
                'declaracion_jurada' => 'verificada',
            ],
        ];

        $pendiente = $datos;
        $pendiente['checklist']['declaracion_jurada'] = 'pendiente';
        $this->postJson('/api/expedientes/4/validacion', $pendiente)
            ->assertUnprocessable()->assertJsonValidationErrors('checklist.declaracion_jurada');

        $sinDeclaracion = $datos;
        unset($sinDeclaracion['checklist']['declaracion_jurada']);
        $this->postJson('/api/expedientes/4/validacion', $sinDeclaracion)
            ->assertUnprocessable()->assertJsonValidationErrors('checklist.declaracion_jurada');

        $this->postJson('/api/expedientes/4/validacion', $datos)
            ->assertOk()->assertJsonPath('estado', 'VALIDADO_CALIDAD');
        $this->assertDatabaseHas('validaciones_calidad', [
            'expediente_id' => 4,
            'editorial_revista' => 'Elsevier',
        ]);
        $this->assertSame($datos['checklist'], json_decode(DB::table('validaciones_calidad')->where('expediente_id', 4)->value('checklist'), true));
    }

    public function test_articulo_en_revision_produce_opinion_favorable_condicionada(): void
    {
        $datos = [
            'resultado' => 'CUMPLE',
            'etapa_revision' => 'proceso de levantamiento de observaciones',
            'checklist' => [
                'revista_indexada' => 'cumple',
                'alcance_reglamento' => 'cumple',
                'afiliacion_universidad' => 'cumple',
                'carta_aceptacion' => 'en_revision',
                'declaracion_jurada' => 'verificada',
            ],
        ];

        $sinEtapa = $datos;
        unset($sinEtapa['etapa_revision']);
        $this->postJson('/api/expedientes/4/validacion', $sinEtapa)
            ->assertUnprocessable()->assertJsonValidationErrors('etapa_revision');

        $this->postJson('/api/expedientes/4/validacion', $datos)
            ->assertOk()->assertJsonPath('estado', 'VALIDADO_CALIDAD');
        $this->assertDatabaseHas('validaciones_calidad', [
            'expediente_id' => 4,
            'opinion_tipo' => 'FAVORABLE_CONDICIONADA',
        ]);
    }

    public function test_observacion_es_opcional_incluso_si_no_cumple(): void
    {
        $datos = $this->datosValidacion();
        $datos['resultado'] = 'NO_CUMPLE';
        $datos['checklist']['afiliacion_universidad'] = 'no_cumple';

        $this->postJson('/api/expedientes/4/validacion', $datos)
            ->assertOk()->assertJsonPath('estado', 'NO_CUMPLE');

        $datos['observacion'] = 'El artículo no declara afiliación a la universidad.';
        $this->postJson('/api/expedientes/4/validacion', $datos)
            ->assertOk()->assertJsonPath('estado', 'NO_CUMPLE');
    }

    public function test_observacion_opcional_no_cambia_el_resultado_del_checklist(): void
    {
        $datos = $this->datosValidacion();
        $datos['observacion'] = 'Sí cumple con el Anexo 2.';

        $this->postJson('/api/expedientes/4/validacion', $datos)
            ->assertOk()->assertJsonPath('estado', 'VALIDADO_CALIDAD');

        $datos['resultado'] = 'NO_CUMPLE';
        $this->postJson('/api/expedientes/4/validacion', $datos)
            ->assertUnprocessable()->assertJsonValidationErrors('resultado');

        $this->assertDatabaseHas('validaciones_calidad', [
            'expediente_id' => 4,
            'resultado' => 'CUMPLE',
            'observacion' => 'Sí cumple con el Anexo 2.',
        ]);
        $this->assertDatabaseCount('observaciones', 1);
    }

    public function test_rechaza_un_resultado_que_contradice_el_checklist(): void
    {
        $datos = $this->datosValidacion('Se corrigió la evaluación anterior.');
        $datos['checklist']['carta_aceptacion'] = 'no_cumple';

        $this->postJson('/api/expedientes/1/validacion', $datos)
            ->assertUnprocessable()->assertJsonValidationErrors('resultado');
        $this->assertDatabaseHas('expedientes', ['id' => 1, 'estado' => 'NO_CUMPLE']);
    }

    public function test_la_lista_ofrece_validar_solo_antes_de_la_primera_evaluacion(): void
    {
        $workflow = app(ExpedienteWorkflow::class);
        $calidad = $this->usuario(2, 'Calidad');

        $iniciales = $workflow->transicionesDisponibles(Expediente::findOrFail(4), $calidad);
        $this->assertSame('validar', $iniciales[0]['accion']['clave']);

        foreach ([1, 2] as $id) {
            $correcciones = $workflow->transicionesDisponibles(Expediente::findOrFail($id), $calidad);
            $this->assertCount(2, $correcciones);
            $this->assertNull($correcciones[0]['accion']);
            $this->assertNull($correcciones[1]['accion']);
        }

        DB::table('cartas_vrin')->insert(['expediente_id' => 2]);
        $this->assertSame([], $workflow->transicionesDisponibles(Expediente::findOrFail(2), $calidad));
    }

    private function datosValidacion(?string $observacion = null): array
    {
        $datos = [
            'resultado' => 'CUMPLE',
            'checklist' => [
                'revista_indexada' => 'cumple',
                'alcance_reglamento' => 'cumple',
                'afiliacion_universidad' => 'cumple',
                'carta_aceptacion' => 'aceptada',
                'declaracion_jurada' => 'verificada',
            ],
        ];
        if ($observacion !== null) {
            $datos['observacion'] = $observacion;
        }

        return $datos;
    }

    private function usuario(int $id, string $rol): Usuario
    {
        $usuario = new Usuario;
        $usuario->forceFill(['id' => $id, 'nombres' => 'Usuario', 'apellidos' => 'Prueba']);
        $usuario->setRelation('rolRef', new Rol(['nombre' => $rol]));

        return $usuario;
    }
}
