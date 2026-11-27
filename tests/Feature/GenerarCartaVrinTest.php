<?php

namespace Tests\Feature;

use App\Jobs\ConvertDocxToPdfJob;
use App\Models\Archivo;
use App\Models\CartaVrin;
use App\Models\DocumentoGenerado;
use App\Models\Expediente;
use App\Models\ExpedienteArticulo;
use App\Models\Resolucion;
use App\Models\Rol;
use App\Models\Usuario;
use App\Services\ConvertidorPdfService;
use App\Services\ExpedienteWorkflow;
use App\Services\PlantillaProcessor;
use App\Services\TokenParserService;
use App\Support\TokensConocidos;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use Tests\TestCase;
use ZipArchive;

class GenerarCartaVrinTest extends TestCase
{
    private string $almacenPrueba;

    private string $raizPruebas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->crearEsquema();

        $this->raizPruebas = storage_path('framework/testing');
        $this->almacenPrueba = $this->raizPruebas.'/carta-vrin-'.Str::uuid();
        $this->app->useStoragePath($this->almacenPrueba);
        File::ensureDirectoryExists(storage_path('app/plantillas'));
        config(['logging.default' => 'null']);
        Queue::fake();

        $usuario = new Usuario;
        $usuario->forceFill(['id' => 1, 'nombres' => 'Usuario', 'apellidos' => 'Prueba']);
        $usuario->setRelation('rolRef', new Rol(['nombre' => 'Secretaría']));
        $this->actingAs($usuario);
        $this->crearDatos();
    }

    protected function tearDown(): void
    {
        PlantillaProcessor::fijarDelimitadores('${', '}');
        if (isset($this->almacenPrueba) && is_dir($this->almacenPrueba)) {
            $raiz = realpath($this->raizPruebas).DIRECTORY_SEPARATOR;
            $ruta = realpath($this->almacenPrueba);
            if ($ruta !== false && str_starts_with($ruta, $raiz)) {
                File::deleteDirectory($ruta);
            }
        }
        parent::tearDown();
    }

    public function test_generar_carta_guarda_datos_documento_y_auditoria(): void
    {
        $respuesta = $this->postJson('/api/expedientes/1/carta-vrin', $this->datosCarta());
        $respuesta->assertCreated()
            ->assertJsonPath('estado', 'EN_ESPERA_OPP')
            ->assertJsonPath('etapa_actual', 2)
            ->assertJsonPath('carta_vrin.numero', 67);
        $this->assertDatabaseHas('cartas_vrin', [
            'expediente_id' => 1, 'numero' => 67, 'anio' => 2026,
            'ciudad' => 'Abancay', 'estado' => 'EMITIDA',
            'asunto' => 'Solicito financiamiento para publicación de artículo',
            'carta_calidad' => 'CARTA N° 015-2026-CALIDAD',
            'registro_mp_calidad' => 'REG-CAL-2026',
        ]);
        $this->assertSame('2026-10-05', CartaVrin::findOrFail(1)->fecha->format('Y-m-d'));
        $this->assertSame('2026-10-02', ExpedienteArticulo::findOrFail(1)->fecha_aceptacion->format('Y-m-d'));
        $this->assertDatabaseHas('expedientes', [
            'id' => 1, 'registro_mp_numero' => '1392-2026', 'estado' => 'EN_ESPERA_OPP', 'etapa_actual' => 2,
        ]);

        $documento = DocumentoGenerado::findOrFail($respuesta->json('documento_generado.id'));
        $this->get("/api/expedientes/1/documentos/{$documento->id}?formato=docx")
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename=CARTA_VRIN_067-2026_v1.docx');
        $this->assertNotEmpty($documento->codigo_verificacion);
        $this->assertLessThanOrEqual(12, strlen($documento->codigo_verificacion));
        $this->assertSame('CARTA_VRIN', $documento->tipo);
        $this->assertSame('1392-2026', $documento->datos['REGISTRO_MESA_PARTES']);
        $this->assertSame('del', $documento->datos['GENERO']);
        $this->assertSame('Solicito financiamiento para publicación de artículo', $documento->datos['ASUNTO_CARTA']);
        $this->assertSame('CARTA N° 015-2026-CALIDAD', $documento->datos['CARTA_CALIDAD']);
        $this->assertSame('REG-CAL-2026', $documento->datos['REGISTRO_MESA_PARTES_CALIDAD']);
        $this->assertSame('2 de octubre del 2026', $documento->datos['FECHA_ACEPTACION']);
        $ruta = storage_path('app/'.$documento->docx_path);
        $this->assertFileExists($ruta);
        $this->assertSame(hash_file('sha256', $ruta), $documento->sha256);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($ruta));
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        $this->assertStringContainsString('067-2026', $xml);
        $this->assertStringContainsString('1392-2026', $xml);
        $this->assertStringContainsString('del docente', $xml);
        $this->assertStringContainsString('Solicito financiamiento para publicación de artículo', $xml);
        $this->assertStringContainsString('2 de octubre del 2026', $xml);
        Queue::assertPushed(ConvertDocxToPdfJob::class,
            fn (ConvertDocxToPdfJob $job): bool => $job->documentoGeneradoId === $documento->id);
        $this->assertDatabaseHas('auditoria', ['expediente_id' => 1, 'accion' => 'documento.generado']);
        $this->assertDatabaseHas('auditoria', ['expediente_id' => 1, 'accion' => 'estado.cambiado']);
    }

    public function test_secretaria_no_puede_generar_carta_sin_validacion_favorable_de_calidad(): void
    {
        DB::table('cartas_opinion_tecnica')->where('expediente_id', 1)->delete();

        $this->postJson('/api/expedientes/1/carta-vrin', $this->datosCarta())->assertStatus(409);
        $this->assertDatabaseMissing('cartas_vrin', ['expediente_id' => 1]);
    }

    public function test_validacion_condicionada_requiere_carta_favorable_antes_de_habilitar_opp(): void
    {
        DB::table('cartas_opinion_tecnica')->where('expediente_id', 1)->delete();
        DB::table('validaciones_calidad')->where('expediente_id', 1)->update([
            'expediente_id' => 1,
            'resultado' => 'CUMPLE',
            'opinion_tipo' => 'FAVORABLE_CONDICIONADA',
            'checklist' => json_encode(['carta_aceptacion' => 'en_revision']),
            'etapa_revision' => 'En revisión editorial',
        ]);

        $transiciones = app(ExpedienteWorkflow::class)->transicionesDisponibles(
            Expediente::findOrFail(1), $this->app['auth']->user(),
        );
        $this->assertFalse(collect($transiciones)->contains(
            fn (array $transicion): bool => $transicion['habilitada'] && ($transicion['accion']['clave'] ?? null) === 'generar_carta',
        ));

        $this->postJson('/api/expedientes/1/carta-vrin', $this->datosCarta())->assertStatus(409);

        DB::table('cartas_opinion_tecnica')->insert([
            'expediente_id' => 1, 'codigo' => '091-2026-CALIDAD', 'tipo' => 'FAVORABLE_CONDICIONADA',
            'numero' => 91, 'anio' => 2026, 'fecha' => '2026-11-26',
        ]);
        $this->postJson('/api/expedientes/1/carta-vrin', $this->datosCarta())
            ->assertCreated()->assertJsonPath('estado', 'EN_ESPERA_OPP');
    }

    public function test_calidad_no_puede_cambiar_la_plantilla_vigente_elegida_por_el_administrador(): void
    {
        $usuario = new Usuario;
        $usuario->forceFill(['id' => 1, 'nombres' => 'Calidad', 'apellidos' => 'Prueba']);
        $usuario->setRelation('rolRef', new Rol(['nombre' => 'Calidad']));
        $this->actingAs($usuario);

        $this->postJson('/api/plantilla-seleccion', [
            'modulo' => 'ARTICULOS', 'tipo_documento_id' => 1, 'plantilla_id' => 1,
        ])->assertForbidden();
    }

    public function test_calidad_genera_opinion_condicionada_con_numero_fecha_y_bloque_correcto(): void
    {
        DB::table('cartas_opinion_tecnica')->where('expediente_id', 1)->delete();
        DB::table('validaciones_calidad')->where('expediente_id', 1)->update([
            'expediente_id' => 1, 'resultado' => 'CUMPLE',
            'opinion_tipo' => 'FAVORABLE_CONDICIONADA',
            'etapa_revision' => 'En revisión editorial',
            'checklist' => '{}',
        ]);
        $word = new PhpWord;
        $seccion = $word->addSection();
        $seccion->addText('CARTA N° ${codigo_carta} — ${fecha}');
        $seccion->addText('Solicitud presentada por ${genero_docente} ${nombre_docente}');
        $seccion->addText('${bloque_aceptado}');
        $seccion->addText('Aceptación oficial');
        $seccion->addText('${/bloque_aceptado}');
        $seccion->addText('${bloque_condicionado}');
        $seccion->addText('Condicionado: ${etapa_revision}');
        $seccion->addText('${/bloque_condicionado}');
        IOFactory::createWriter($word, 'Word2007')->save(storage_path('app/plantillas/opinion.docx'));
        DB::table('tipos_documento_plantilla')->insert(['id' => 3, 'codigo' => 'OPINION_TECNICA']);
        DB::table('plantillas')->insert([
            'id' => 3, 'estado' => 'ACTIVO', 'archivo_path' => 'plantillas/opinion.docx',
            'tokens' => json_encode(['codigo_carta', 'fecha', 'etapa_revision', 'genero_docente']),
        ]);
        DB::table('plantilla_seleccionada')->insert([
            'modulo' => 'ARTICULOS', 'tipo_documento_id' => 3, 'plantilla_id' => 3,
        ]);
        $tokensPlantilla = app(TokenParserService::class)->extraer(storage_path('app/plantillas/opinion.docx'));
        $this->assertContains('genero_docente', $tokensPlantilla);
        $this->assertSame([], TokensConocidos::sinMapeo($tokensPlantilla, 'OPINION_TECNICA'));
        $usuario = new Usuario;
        $usuario->forceFill(['id' => 1, 'nombres' => 'Calidad', 'apellidos' => 'Prueba']);
        $usuario->setRelation('rolRef', new Rol(['nombre' => 'Calidad']));
        $this->actingAs($usuario);

        $this->postJson('/api/expedientes/1/opinion-tecnica', [
            'numero' => 91, 'fecha' => '2026-11-26', 'serie' => 'FLC-VRIN-UNAMBA',
            'denominacion_anio' => 'Año de prueba', 'saludo_destinatario' => 'Señor:',
            'destinatario' => 'Destinatario', 'cargo_destinatario' => 'Vicerrector',
            'firmante' => 'Firmante', 'cargo_firmante' => 'Especialista',
        ])->assertCreated()->assertJsonPath('carta.codigo', '091-2026-FLC-VRIN-UNAMBA');

        $documento = DocumentoGenerado::where('expediente_id', 1)->where('tipo', 'OPINION_TECNICA')->firstOrFail();
        $this->assertSame('el', $documento->datos['genero_docente']);
        $this->get("/api/expedientes/1/documentos/{$documento->id}?formato=docx")
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename=CARTA_CALIDAD_091-2026-FLC-VRIN-UNAMBA_v1.docx');
        $this->postJson("/api/expedientes/1/documentos/{$documento->id}/drive")->assertForbidden();
        $secretaria = new Usuario;
        $secretaria->forceFill(['id' => 2, 'nombres' => 'Secretaría', 'apellidos' => 'Prueba']);
        $secretaria->setRelation('rolRef', new Rol(['nombre' => 'Secretaría']));
        $this->actingAs($secretaria);
        $this->get("/api/expedientes/1/documentos/{$documento->id}?formato=docx")->assertForbidden();
        $this->get("/api/expedientes/1/documentos/{$documento->id}?formato=pdf")->assertForbidden();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(storage_path('app/'.$documento->docx_path)));
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        $this->assertStringContainsString('Condicionado: En revisión editorial', $xml);
        $this->assertStringContainsString('Solicitud presentada por el Dr. Docente Prueba Ejemplo', $xml);
        $this->assertStringNotContainsString('Aceptación oficial', $xml);
        $this->assertStringNotContainsString('${', $xml);

        $this->actingAs($usuario);
        $this->postJson('/api/expedientes/1/opinion-tecnica', [
            'numero' => 92, 'fecha' => '2026-11-27', 'serie' => 'FLC-VRIN-UNAMBA',
            'denominacion_anio' => 'Año de prueba', 'saludo_destinatario' => 'Señor:',
            'destinatario' => 'Destinatario', 'cargo_destinatario' => 'Vicerrector',
            'firmante' => 'Firmante', 'cargo_firmante' => 'Especialista',
        ])->assertCreated()->assertJsonPath('documento.version', 2);
        $this->assertDatabaseHas('cartas_opinion_tecnica', ['expediente_id' => 1, 'numero' => 91, 'es_vigente' => 0]);
        $this->assertDatabaseHas('cartas_opinion_tecnica', ['expediente_id' => 1, 'numero' => 92, 'es_vigente' => 1]);
        $this->assertDatabaseHas('documentos_generados', ['id' => $documento->id, 'es_vigente' => 0]);
        $this->assertSame(1, DocumentoGenerado::where('expediente_id', 1)->where('tipo', 'OPINION_TECNICA')
            ->where('es_vigente', true)->count());

        $this->postJson('/api/expedientes/1/validacion', [
            'resultado' => 'CUMPLE',
            'checklist' => [
                'revista_indexada' => 'cumple', 'alcance_reglamento' => 'cumple',
                'afiliacion_universidad' => 'cumple', 'carta_aceptacion' => 'aceptada',
                'declaracion_jurada' => 'verificada',
            ],
            'observacion' => 'Se recibió la aceptación oficial de la revista.',
        ])->assertOk()->assertJsonPath('estado', 'VALIDADO_CALIDAD');
        $this->assertDatabaseHas('documentos_generados', ['id' => $documento->id, 'es_vigente' => 0]);
        DB::table('docentes')->where('id', 1)->update(['genero' => 'FEMENINO']);
        DB::table('expedientes')->where('id', 1)->update(['grado' => 'Dra.']);
        $this->actingAs($secretaria);
        $this->postJson('/api/expedientes/1/carta-vrin', $this->datosCarta())->assertStatus(409);
        $this->actingAs($usuario);

        $this->postJson('/api/expedientes/1/opinion-tecnica', [
            'numero' => 93, 'fecha' => '2026-11-27', 'serie' => 'FLC-VRIN-UNAMBA',
            'denominacion_anio' => 'Año de prueba', 'saludo_destinatario' => 'Señor:',
            'destinatario' => 'Destinatario', 'cargo_destinatario' => 'Vicerrector',
            'firmante' => 'Firmante', 'cargo_firmante' => 'Especialista',
        ])->assertCreated()->assertJsonPath('carta.tipo', 'FAVORABLE')
            ->assertJsonPath('documento.version', 3);
        $segundaCarta = DocumentoGenerado::where('expediente_id', 1)->where('tipo', 'OPINION_TECNICA')
            ->where('es_vigente', true)->firstOrFail();
        $this->assertSame('la', $segundaCarta->datos['genero_docente']);
        $this->assertStringContainsString('Solicitud presentada por la Dra. Docente Prueba Ejemplo',
            $this->textoDocumentoWord(File::get(storage_path('app/'.$segundaCarta->docx_path))));
        $this->assertDatabaseHas('cartas_opinion_tecnica', [
            'expediente_id' => 1, 'numero' => 91, 'es_vigente' => 0,
        ]);
        $this->assertDatabaseHas('cartas_opinion_tecnica', [
            'expediente_id' => 1, 'numero' => 92, 'es_vigente' => 0,
        ]);
        $this->assertDatabaseHas('cartas_opinion_tecnica', [
            'expediente_id' => 1, 'numero' => 93, 'es_vigente' => 1,
        ]);
        $this->actingAs($secretaria);
        $this->postJson('/api/expedientes/1/carta-vrin', $this->datosCarta())
            ->assertCreated()->assertJsonPath('estado', 'EN_ESPERA_OPP');
    }

    public function test_calidad_genera_opinion_no_favorable_y_opp_permanece_bloqueado(): void
    {
        DB::table('cartas_opinion_tecnica')->where('expediente_id', 1)->delete();
        DB::table('expedientes')->where('id', 1)->update(['estado' => 'NO_CUMPLE']);
        DB::table('validaciones_calidad')->where('expediente_id', 1)->update([
            'expediente_id' => 1, 'resultado' => 'NO_CUMPLE', 'opinion_tipo' => 'DESFAVORABLE',
            'checklist' => json_encode([
                'revista_indexada' => 'no_cumple', 'alcance_reglamento' => 'cumple',
                'afiliacion_universidad' => 'cumple', 'carta_aceptacion' => 'no_cumple',
                'declaracion_jurada' => 'no_presentada',
            ]),
            'observacion' => 'Falta acreditar la indexación de la revista.',
        ]);
        $word = new PhpWord;
        $seccion = $word->addSection();
        $seccion->addText('${bloque_aceptado}');
        $seccion->addText('Tengo el agrado de dirigirme a usted para informar que cumple.');
        $seccion->addText('Al respecto, el artículo científico cuenta con aceptación oficial.');
        $seccion->addText('Como resultado de la evaluación, se verificó el cumplimiento.');
        $seccion->addText('De acuerdo con la evaluación realizada, se concluye que cumple.');
        $seccion->addText('Por lo expuesto, se emite OPINIÓN TÉCNICA FAVORABLE.');
        $seccion->addText('${/bloque_aceptado}');
        $seccion->addText('${bloque_condicionado}');
        $seccion->addText('Opinión condicionada');
        $seccion->addText('${/bloque_condicionado}');
        IOFactory::createWriter($word, 'Word2007')->save(storage_path('app/plantillas/opinion-desfavorable.docx'));
        DB::table('tipos_documento_plantilla')->insert(['id' => 3, 'codigo' => 'OPINION_TECNICA']);
        DB::table('plantillas')->insert([
            'id' => 3, 'estado' => 'ACTIVO', 'archivo_path' => 'plantillas/opinion-desfavorable.docx',
            'tokens' => '[]',
        ]);
        DB::table('plantilla_seleccionada')->insert([
            'modulo' => 'ARTICULOS', 'tipo_documento_id' => 3, 'plantilla_id' => 3,
        ]);
        $calidad = new Usuario;
        $calidad->forceFill(['id' => 1, 'nombres' => 'Calidad', 'apellidos' => 'Prueba']);
        $calidad->setRelation('rolRef', new Rol(['nombre' => 'Calidad']));
        $this->actingAs($calidad);

        $this->postJson('/api/expedientes/1/opinion-tecnica', [
            'numero' => 92, 'fecha' => '2026-11-26', 'serie' => 'FLC-VRIN-UNAMBA',
            'denominacion_anio' => 'Año de prueba', 'saludo_destinatario' => 'Señor:',
            'destinatario' => 'Destinatario', 'cargo_destinatario' => 'Vicerrector',
            'firmante' => 'Firmante', 'cargo_firmante' => 'Especialista',
        ])->assertCreated()->assertJsonPath('carta.tipo', 'DESFAVORABLE');
        $documento = DocumentoGenerado::where('expediente_id', 1)->where('tipo', 'OPINION_TECNICA')->firstOrFail();
        $texto = $this->textoDocumentoWord(File::get(storage_path('app/'.$documento->docx_path)));
        $this->assertStringContainsString('OPINIÓN TÉCNICA NO FAVORABLE', $texto);
        $this->assertStringContainsString('Falta acreditar la indexación de la revista.', $texto);
        $this->assertStringNotContainsString('Opinión condicionada', $texto);
        $this->assertStringNotContainsString('se verificó el cumplimiento', $texto);

        $secretaria = new Usuario;
        $secretaria->forceFill(['id' => 2, 'nombres' => 'Secretaría', 'apellidos' => 'Prueba']);
        $secretaria->setRelation('rolRef', new Rol(['nombre' => 'Secretaría']));
        $this->actingAs($secretaria);
        $this->postJson('/api/expedientes/1/carta-vrin', $this->datosCarta())->assertStatus(409);
        $administrador = new Usuario;
        $administrador->forceFill(['id' => 3, 'nombres' => 'Administrador', 'apellidos' => 'Prueba']);
        $administrador->setRelation('rolRef', new Rol(['nombre' => 'Administrador General']));
        $this->actingAs($administrador);
        $this->postJson('/api/expedientes/1/carta-vrin', $this->datosCarta())->assertStatus(409);
        $this->assertDatabaseMissing('cartas_vrin', ['expediente_id' => 1]);
    }

    public function test_calidad_no_puede_generar_opinion_antes_de_validar(): void
    {
        DB::table('cartas_opinion_tecnica')->where('expediente_id', 1)->delete();
        DB::table('expedientes')->where('id', 1)->update(['estado' => 'EN_REVISION_CALIDAD']);
        $calidad = new Usuario;
        $calidad->forceFill(['id' => 1, 'nombres' => 'Calidad', 'apellidos' => 'Prueba']);
        $calidad->setRelation('rolRef', new Rol(['nombre' => 'Calidad']));
        $this->actingAs($calidad);

        $this->postJson('/api/expedientes/1/opinion-tecnica', [
            'numero' => 93, 'fecha' => '2026-11-26', 'serie' => 'FLC-VRIN-UNAMBA',
            'denominacion_anio' => 'Año de prueba', 'saludo_destinatario' => 'Señor:',
            'destinatario' => 'Destinatario', 'cargo_destinatario' => 'Vicerrector',
            'firmante' => 'Firmante', 'cargo_firmante' => 'Especialista',
        ])->assertStatus(409);
        $this->assertDatabaseMissing('cartas_opinion_tecnica', ['expediente_id' => 1]);
    }

    public function test_el_paso_dos_guarda_el_registro_docente_faltante_y_lo_usa_en_la_carta(): void
    {
        $datos = $this->datosCarta();
        unset($datos['registro_mp_numero'], $datos['fecha_aceptacion']);
        $datos['carta_docente_registro_numero'] = 'REG-456-2026';
        $datos['carta_docente_registro_fecha'] = '2026-10-03';

        $respuesta = $this->postJson('/api/expedientes/1/carta-vrin', $datos)->assertCreated();

        $this->assertDatabaseHas('expedientes', [
            'id' => 1,
            'carta_docente_registro_numero' => 'REG-456-2026',
        ]);
        $this->assertStringStartsWith('2026-10-03', (string) DB::table('expedientes')->where('id', 1)->value('carta_docente_registro_fecha'));
        $this->assertSame('2026-10-03', ExpedienteArticulo::findOrFail(1)->fecha_aceptacion->format('Y-m-d'));
        $documento = DocumentoGenerado::findOrFail($respuesta->json('documento_generado.id'));
        $this->assertSame('REG-456-2026', $documento->datos['REGISTRO_MESA_PARTES']);
        $this->assertSame('3 de octubre del 2026', $documento->datos['FECHA_ACEPTACION']);
    }

    public function test_editar_expediente_validado_requiere_nueva_revision_de_calidad(): void
    {
        DB::table('cartas_opinion_tecnica')->where('expediente_id', 1)->delete();
        DB::table('expedientes')->where('id', 1)->update(['estado' => 'VALIDADO_CALIDAD']);
        DB::table('validaciones_calidad')->where('expediente_id', 1)->update([
            'expediente_id' => 1, 'resultado' => 'CUMPLE', 'checklist' => '{}',
        ]);

        $datos = [
            'carta_docente_numero' => '017-2026',
            'carta_docente_registro_numero' => '1392-2026',
            'carta_docente_registro_fecha' => '2026-10-03',
            'carta_docente_fecha' => '2026-10-01',
            'docente_id' => 1,
            'facultad_id' => 1,
            'titulo' => 'Artículo corregido',
            'revista' => 'Revista de prueba',
            'base_indexadora' => 'Scopus',
            'cuartil' => 'Q1',
            'monto_solicitado' => 1500,
            'documentos_completos' => true,
        ];

        $this->putJson('/api/expedientes/1', $datos)
            ->assertOk()
            ->assertJsonPath('data.estado', 'EN_REVISION_CALIDAD');
        $this->assertDatabaseHas('expediente_articulos', ['expediente_id' => 1, 'titulo' => 'Artículo corregido']);
        $this->assertDatabaseMissing('validaciones_calidad', ['expediente_id' => 1]);
    }

    public function test_guardar_sin_cambios_conserva_la_validacion_de_calidad(): void
    {
        DB::table('cartas_opinion_tecnica')->where('expediente_id', 1)->delete();
        DB::table('expedientes')->where('id', 1)->update([
            'estado' => 'VALIDADO_CALIDAD',
            'carta_docente_registro_numero' => '1392-2026',
            'carta_docente_registro_fecha' => '2026-10-03',
        ]);
        DB::table('validaciones_calidad')->where('expediente_id', 1)->update([
            'expediente_id' => 1, 'resultado' => 'CUMPLE', 'checklist' => '{}',
        ]);

        $this->putJson('/api/expedientes/1', [
            'carta_docente_numero' => '017-2026',
            'carta_docente_registro_numero' => '1392-2026',
            'carta_docente_registro_fecha' => '2026-10-03',
            'carta_docente_fecha' => '2026-10-01',
            'docente_id' => 1,
            'facultad_id' => 1,
            'titulo' => 'Artículo de prueba',
            'revista' => 'Revista de prueba',
            'base_indexadora' => 'Scopus',
            'cuartil' => 'Q1',
            'monto_solicitado' => 1500,
            'documentos_completos' => true,
        ])->assertOk()->assertJsonPath('data.estado', 'VALIDADO_CALIDAD');

        $this->assertDatabaseHas('validaciones_calidad', ['expediente_id' => 1, 'resultado' => 'CUMPLE']);
    }

    public function test_la_plantilla_opp_v2_reemplaza_todas_las_referencias_en_la_vista_previa(): void
    {
        $ruta = storage_path('app/plantillas/carta-opp-v2.docx');
        File::copy(resource_path('plantillas/plantilla_carta_opp_v2.docx'), $ruta);
        $tokens = app(TokenParserService::class)->extraer($ruta);
        $this->assertCount(18, $tokens);
        $this->assertContains('ANIO', $tokens);
        $this->assertNotContains('CIUDAD', $tokens);
        $this->assertNotContains('ASUNTO_CARTA', $tokens);
        $this->assertNotContains('REGLAMENTO_BASE', $tokens);
        DB::table('plantillas')->where('id', 1)->update([
            'archivo_path' => 'plantillas/carta-opp-v2.docx',
            'tokens' => json_encode($tokens),
        ]);

        $sinCalidad = $this->datosCarta();
        unset($sinCalidad['carta_calidad'], $sinCalidad['registro_mp_calidad']);
        $this->postJson('/api/expedientes/1/carta-vrin/preview', $sinCalidad)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['registro_mp_calidad', 'carta_docente_registro_fecha']);

        $datos = $this->datosCarta();
        $datos['anio'] = 2027;
        $datos['fecha'] = '2027-02-01';
        $datos['carta_docente_registro_fecha'] = '2026-10-03';
        $fechaIncoherente = [...$datos, 'carta_docente_registro_fecha' => '2025-10-03'];
        $this->postJson('/api/expedientes/1/carta-vrin/preview', $fechaIncoherente)
            ->assertStatus(409);
        $respuesta = $this->postJson('/api/expedientes/1/carta-vrin/preview', $datos)->assertOk();
        $xml = $this->textoDocumentoWord($respuesta->getContent());

        $this->assertStringContainsString('CARTA N° 015-2026-CALIDAD', $xml);
        $this->assertStringContainsString('REG-CAL-2026', $xml);
        $this->assertStringContainsString('Escuela de prueba', $xml);
        $this->assertStringContainsString('Resolución N.º 411-2026-R-UNAMBA', $xml);
        $this->assertStringContainsString('067-2027', $xml);
        $this->assertStringContainsString('1392-2026', $xml);
        $this->assertStringNotContainsString('1392-2026-2026', $xml);
        $this->assertStringNotContainsString('&lt;&lt;', $xml);
        $texto = html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
        $this->assertStringContainsString('Tamburco,', $texto);
        $this->assertStringNotContainsString('Abancay,', $texto);

        $generada = $this->postJson('/api/expedientes/1/carta-vrin', $datos)->assertCreated();
        $documento = DocumentoGenerado::findOrFail($generada->json('documento_generado.id'));
        $this->assertSame('2026', $documento->datos['ANIO']);
        $this->assertSame('1392', $documento->datos['REGISTRO_MESA_PARTES']);
    }

    public function test_la_carta_usa_tamburco_como_ciudad_predeterminada(): void
    {
        $datos = $this->datosCarta();
        unset($datos['ciudad']);

        $this->postJson('/api/expedientes/1/carta-vrin', $datos)->assertCreated();

        $this->assertDatabaseHas('cartas_vrin', [
            'expediente_id' => 1,
            'ciudad' => 'Tamburco',
        ]);
    }

    public function test_la_carta_usa_de_la_para_una_docente_y_lo_muestra_en_la_vista_previa(): void
    {
        DB::table('docentes')->where('id', 1)->update(['genero' => 'FEMENINO']);

        $preview = $this->postJson('/api/expedientes/1/carta-vrin/preview', $this->datosCarta())->assertOk();
        $this->assertStringContainsString('de la docente', $this->textoDocumentoWord($preview->getContent()));

        $respuesta = $this->postJson('/api/expedientes/1/carta-vrin', $this->datosCarta())->assertCreated();
        $documento = DocumentoGenerado::findOrFail($respuesta->json('documento_generado.id'));
        $this->assertSame('de la', $documento->datos['GENERO']);
        $this->assertStringContainsString('de la docente', $this->textoDocumentoWord(File::get(storage_path('app/'.$documento->docx_path))));
    }

    public function test_analiza_la_carta_opp_y_guarda_el_borrador_antes_de_generar_resolucion(): void
    {
        $this->postJson('/api/expedientes/1/carta-vrin', $this->datosCarta())->assertCreated();
        config(['services.gemini.api_key' => 'test-key']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode([
                'disponibilidad' => 'SI', 'monto_aprobado' => 1500, 'meta_presupuestal' => '017',
                'especifica_gasto' => '2.3.27.11', 'fuente_financiamiento' => 'Recursos ordinarios',
                'carta_numero' => '017-2026-OPP', 'carta_fecha' => '2026-10-05',
                'registro_vrin_numero' => '1538-2026-VRIN', 'registro_vrin_fecha' => '2026-10-06',
            ])]]]]],
        ])]);

        $this->postJson('/api/expedientes/1/respuesta-opp/ocr', [
            'archivo' => UploadedFile::fake()->create('respuesta-opp.pdf', 100, 'application/pdf'),
        ])->assertOk()->assertJsonPath('datos.meta_presupuestal', '017')
            ->assertJsonPath('datos.carta_numero', '017-2026-OPP');

        $this->assertDatabaseCount('respuestas_opp', 0);
        DB::table('expediente_articulos')->where('expediente_id', 1)->update(['monto_solicitado' => 2000]);
        $this->postJson('/api/expedientes/1/respuesta-opp', [
            'disponibilidad' => 'SI', 'monto_aprobado' => 1500, 'meta_presupuestal' => '017',
            'especifica_gasto' => '2.3.27.11', 'fuente_financiamiento' => 'Recursos ordinarios',
            'carta_numero' => '017-2026-OPP', 'carta_fecha' => '2026-10-05',
            'registro_vrin_numero' => '1538-2026-VRIN', 'registro_vrin_fecha' => '2026-10-06',
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'resolucion_numero', 'resolucion_anio', 'resolucion_fecha_emision',
            'resolucion_carta_especialista_investigacion',
            'resolucion_fecha_carta_especialista_investigacion',
        ]);
        $this->assertDatabaseCount('respuestas_opp', 0);
        $this->postJson('/api/expedientes/1/respuesta-opp', [
            'disponibilidad' => 'SI', 'monto_aprobado' => 1500, 'meta_presupuestal' => '017',
            'especifica_gasto' => '2.3.27.11', 'fuente_financiamiento' => 'Recursos ordinarios',
            'carta_numero' => '017-2026-OPP', 'carta_fecha' => '2026-10-05',
            'registro_vrin_numero' => '1538-2026-VRIN', 'registro_vrin_fecha' => '2026-10-06',
            'resolucion_numero' => 13, 'resolucion_anio' => 2026, 'resolucion_fecha_emision' => '2026-10-07',
            'resolucion_carta_especialista_investigacion' => 'CARTA N° 042-2026',
            'resolucion_fecha_carta_especialista_investigacion' => '2026-10-04',
        ])->assertCreated()->assertJsonPath('estado', 'DISPONIBILIDAD_CONFIRMADA');
        $this->assertDatabaseHas('respuestas_opp', ['expediente_id' => 1, 'meta_presupuestal' => '017']);
        $this->assertDatabaseHas('expediente_articulos', ['expediente_id' => 1, 'monto_solicitado' => 1500]);
        $borrador = json_decode(DB::table('expedientes')->where('id', 1)->value('resolucion_borrador'), true);
        $this->assertSame(13, $borrador['numero']);
        $this->assertSame('CARTA N° 042-2026', $borrador['carta_especialista_investigacion']);
        $this->assertSame('2026-10-04', $borrador['fecha_carta_especialista_investigacion']);
        $this->assertDatabaseCount('resoluciones', 0);

        $plantilla = new PhpWord;
        $plantilla->addSection()->addText('Resolución {{numero_resolucion}} / <<CARTA_OPP>> / <<META>> / <<CARTA_ESPECIALISTA_INVESTIGACION>> / <<FECHA_CARTA_ESPECIALISTA_INVESTIGACION>> / <<GENERO>> docente');
        IOFactory::createWriter($plantilla, 'Word2007')->save(storage_path('app/plantillas/resolucion.docx'));
        DB::table('tipos_documento_plantilla')->insert(['id' => 2, 'codigo' => 'RESOLUCION']);
        DB::table('plantillas')->insert([
            'id' => 2, 'estado' => 'ACTIVO', 'archivo_path' => 'plantillas/resolucion.docx',
            'tokens' => json_encode(['numero_resolucion', 'CARTA_OPP', 'META', 'CARTA_ESPECIALISTA_INVESTIGACION', 'FECHA_CARTA_ESPECIALISTA_INVESTIGACION', 'GENERO']),
        ]);
        DB::table('plantilla_seleccionada')->insert([
            'modulo' => 'ARTICULOS', 'tipo_documento_id' => 2, 'plantilla_id' => 2,
        ]);
        $this->mock(ConvertidorPdfService::class, function ($mock): void {
            $mock->shouldReceive('convertir')->once()->andReturnUsing(function (string $docx): string {
                $zip = new ZipArchive;
                $this->assertTrue($zip->open($docx));
                $xml = $zip->getFromName('word/document.xml');
                $zip->close();
                $this->assertStringContainsString('013', $xml);
                $this->assertStringContainsString('017-2026-OPP', $xml);
                $this->assertStringContainsString('017', $xml);
                $this->assertStringContainsString('CARTA N° 042-2026', $xml);
                $this->assertStringContainsString('4 de octubre del 2026', $xml);
                $this->assertStringContainsString('del docente', $xml);
                $pdf = dirname($docx).'/resolucion.pdf';
                File::put($pdf, '%PDF-1.4 resolucion');

                return $pdf;
            });
        });
        $this->postJson('/api/expedientes/1/resolucion/preview', [
            'numero' => 13, 'anio' => 2026, 'fecha_emision' => '2026-10-07',
            'carta_especialista_investigacion' => 'CARTA N° 042-2026',
            'fecha_carta_especialista_investigacion' => '2026-10-04',
        ])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertDatabaseCount('resoluciones', 0);
        $this->assertDatabaseCount('documentos_generados', 1);

        $this->putJson('/api/expedientes/1/respuesta-opp', [
            'disponibilidad' => 'SI', 'monto_aprobado' => 1400, 'meta_presupuestal' => '018',
            'especifica_gasto' => '2.3.27.11', 'fuente_financiamiento' => 'Recursos ordinarios',
            'carta_numero' => '017-2026-OPP', 'carta_fecha' => '2026-10-05',
            'registro_vrin_numero' => '1538-2026-VRIN', 'registro_vrin_fecha' => '2026-10-06',
            'resolucion_numero' => 14, 'resolucion_anio' => 2026, 'resolucion_fecha_emision' => '2026-10-08',
            'resolucion_carta_especialista_investigacion' => 'CARTA N° 042-2026',
            'resolucion_fecha_carta_especialista_investigacion' => '2026-10-04',
        ])->assertOk()->assertJsonPath('resolucion_borrador.numero', 14);
        $this->assertDatabaseHas('respuestas_opp', ['expediente_id' => 1, 'meta_presupuestal' => '018']);
        $this->assertDatabaseHas('expediente_articulos', ['expediente_id' => 1, 'monto_solicitado' => 1400]);

        $this->postJson('/api/expedientes/1/resolucion/generar', [
            'numero' => 14, 'anio' => 2026, 'fecha_emision' => '2026-10-08',
            'carta_especialista_investigacion' => 'CARTA N° 043-2026',
            'fecha_carta_especialista_investigacion' => '2026-10-05',
        ])->assertCreated()->assertJsonPath('estado', 'RESOLUCION_EMITIDA');
        $this->assertDatabaseHas('resoluciones', ['expediente_id' => 1, 'numero' => 14, 'carta_especialista_investigacion' => 'CARTA N° 043-2026']);
        $this->assertSame('2026-10-05', Resolucion::findOrFail(1)->fecha_carta_especialista_investigacion->format('Y-m-d'));
        $documento = DocumentoGenerado::where('tipo', 'RESOLUCION')->firstOrFail();
        $this->assertSame('018', $documento->datos['META']);
        $this->assertSame('014', $documento->datos['numero_resolucion']);
        $this->assertSame('CARTA N° 043-2026', $documento->datos['CARTA_ESPECIALISTA_INVESTIGACION']);
        $this->assertSame('del', $documento->datos['GENERO']);
        $this->assertFileExists(storage_path('app/'.$documento->docx_path));
    }

    public function test_dos_cartas_reciben_codigos_de_verificacion_distintos(): void
    {
        $this->postJson('/api/expedientes/1/carta-vrin', $this->datosCarta())->assertCreated();
        $this->postJson('/api/expedientes/2/carta-vrin', $this->datosCarta(68))->assertCreated();
        $codigos = DocumentoGenerado::pluck('codigo_verificacion');
        $this->assertCount(2, $codigos);
        $this->assertCount(2, $codigos->unique());
    }

    public function test_ver_carta_genera_el_pdf_si_la_cola_aun_no_lo_convirtio(): void
    {
        $this->postJson('/api/expedientes/1/carta-vrin', $this->datosCarta())->assertCreated();
        $documento = DocumentoGenerado::sole();
        $this->assertNull($documento->pdf_path);

        $this->partialMock(ConvertidorPdfService::class, function ($mock): void {
            $mock->shouldReceive('convertir')->once()->andReturnUsing(function (string $docx): string {
                $pdf = substr($docx, 0, -strlen('.docx')).'.pdf';
                File::put($pdf, '%PDF-1.4 carta generada');

                return $pdf;
            });
        });

        $ruta = "/api/expedientes/1/documentos/{$documento->id}?formato=pdf";
        $this->get($ruta)->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'inline; filename=CARTA_VRIN_067-2026_v1.pdf');
        $this->assertNotNull($documento->refresh()->pdf_path);
        $this->assertFileExists(storage_path('app/'.$documento->pdf_path));
        $this->get($ruta)->assertOk();
        (new ConvertDocxToPdfJob($documento->id))->handle();
    }

    public function test_sin_plantilla_revierte_la_carta_y_el_cambio_de_etapa(): void
    {
        DB::table('plantilla_seleccionada')->delete();
        $this->postJson('/api/expedientes/1/carta-vrin', $this->datosCarta())->assertConflict();
        $this->assertDatabaseCount('cartas_vrin', 0);
        $this->assertDatabaseCount('documentos_generados', 0);
        $this->assertDatabaseHas('expediente_articulos', ['expediente_id' => 1, 'fecha_aceptacion' => null]);
        $this->assertDatabaseHas('expedientes', [
            'id' => 1, 'estado' => 'VALIDADO_CALIDAD', 'etapa_actual' => 1, 'registro_mp_numero' => null,
        ]);
        Queue::assertNothingPushed();
    }

    public function test_preview_entrega_word_sin_convertir_a_pdf(): void
    {
        $this->mock(ConvertidorPdfService::class, function ($mock): void {
            $mock->shouldNotReceive('convertir');
        });
        $respuesta = $this->postJson('/api/expedientes/1/carta-vrin/preview', $this->datosCarta());
        $respuesta->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $this->assertStringStartsWith('PK', $respuesta->getContent());
        $this->assertDatabaseCount('documentos_generados', 0);
        $this->assertSame([], File::directories(storage_path('app/previews')));
    }

    public function test_preview_pdf_sigue_disponible_para_mostrar_la_carta_en_el_modal(): void
    {
        $this->mock(ConvertidorPdfService::class, function ($mock): void {
            $mock->shouldReceive('convertir')->once()->andReturnUsing(function (string $docx): string {
                $pdf = substr($docx, 0, -strlen('.docx')).'.pdf';
                File::put($pdf, '%PDF-1.4 preview');

                return $pdf;
            });
        });

        $respuesta = $this->postJson('/api/expedientes/1/carta-vrin/preview?formato=pdf', $this->datosCarta());
        $respuesta->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $respuesta->getContent());
        $this->assertDatabaseCount('documentos_generados', 0);
    }

    public function test_preview_utiliza_la_plantilla_y_no_guarda_el_expediente(): void
    {
        $this->mock(ConvertidorPdfService::class, function ($mock): void {
            $mock->shouldNotReceive('convertir');
        });
        $datos = $this->datosCarta();
        unset($datos['fecha_aceptacion']);
        $datos['carta_docente_registro_fecha'] = '2026-10-03';
        $respuesta = $this->postJson('/api/expedientes/1/carta-vrin/preview', $datos);
        $respuesta->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $archivo = tempnam(sys_get_temp_dir(), 'carta-preview-');
        try {
            File::put($archivo, $respuesta->getContent());
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($archivo));
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();
            $this->assertStringContainsString('067-2026', $xml);
            $this->assertStringContainsString('1392-2026', $xml);
            $this->assertStringContainsString($datos['asunto'], $xml);
            $this->assertStringContainsString('3 de octubre del 2026', $xml);
        } finally {
            File::delete($archivo);
        }
        $this->assertDatabaseCount('cartas_vrin', 0);
        $this->assertDatabaseCount('documentos_generados', 0);
        $this->assertDatabaseHas('expedientes', ['id' => 1, 'estado' => 'VALIDADO_CALIDAD', 'registro_mp_numero' => null]);
        $this->assertSame([], File::directories(storage_path('app/previews')));
        Queue::assertNothingPushed();
    }

    public function test_editar_conserva_historial_y_crea_una_unica_version_vigente(): void
    {
        $this->postJson('/api/expedientes/1/carta-vrin', $this->datosCarta())->assertCreated();
        $anterior = DocumentoGenerado::firstOrFail();
        $datos = [...$this->datosCarta(), 'version_actual' => 1, 'asunto' => 'Asunto actualizado'];
        $this->putJson('/api/expedientes/1/carta-vrin', $datos)->assertOk();
        $this->assertDatabaseCount('cartas_vrin', 1);
        $this->assertDatabaseCount('documentos_generados', 2);
        $this->assertFalse($anterior->refresh()->es_vigente);
        $this->assertSame($this->datosCarta()['asunto'], $anterior->datos['ASUNTO_CARTA']);
        $vigente = DocumentoGenerado::where('es_vigente', true)->sole();
        $this->assertEquals(2, $vigente->version);
        $this->assertSame('Asunto actualizado', $vigente->datos['ASUNTO_CARTA']);
        $this->assertFileExists(storage_path('app/'.$anterior->docx_path));
        $this->assertDatabaseHas('expedientes', ['id' => 1, 'estado' => 'EN_ESPERA_OPP', 'etapa_actual' => 2]);
    }

    public function test_edicion_desactualizada_o_numero_duplicado_no_reemplaza_la_carta(): void
    {
        $this->postJson('/api/expedientes/1/carta-vrin', $this->datosCarta())->assertCreated();
        $this->postJson('/api/expedientes/2/carta-vrin', $this->datosCarta(68))->assertCreated();
        $this->putJson('/api/expedientes/1/carta-vrin', [...$this->datosCarta(), 'version_actual' => 2])->assertConflict();
        $this->putJson('/api/expedientes/1/carta-vrin', [...$this->datosCarta(68), 'version_actual' => 1])->assertConflict();
        $this->assertDatabaseCount('documentos_generados', 2);
        $this->assertDatabaseHas('cartas_vrin', ['expediente_id' => 1, 'numero' => 67]);
        $this->assertEquals(2, DocumentoGenerado::where('es_vigente', true)->count());
    }

    public function test_fallo_de_generacion_conserva_la_version_vigente_y_los_datos(): void
    {
        $this->postJson('/api/expedientes/1/carta-vrin', $this->datosCarta())->assertCreated();
        DB::table('plantilla_seleccionada')->delete();
        $this->putJson('/api/expedientes/1/carta-vrin', [...$this->datosCarta(), 'version_actual' => 1, 'asunto' => 'No guardar'])->assertConflict();
        $this->assertDatabaseCount('documentos_generados', 1);
        $this->assertTrue(DocumentoGenerado::sole()->es_vigente);
        $this->assertSame($this->datosCarta()['asunto'], CartaVrin::sole()->asunto);
    }

    public function test_permite_editar_la_carta_en_los_pasos_posteriores_sin_cambiar_el_estado(): void
    {
        $this->postJson('/api/expedientes/1/carta-vrin', $this->datosCarta())->assertCreated();
        foreach (['DISPONIBILIDAD_CONFIRMADA', 'RESOLUCION_EMITIDA'] as $indice => $estado) {
            DB::table('expedientes')->where('id', 1)->update(['estado' => $estado, 'etapa_actual' => $indice + 2]);
            $this->putJson('/api/expedientes/1/carta-vrin', [...$this->datosCarta(),
                'version_actual' => $indice + 1, 'asunto' => "Edición en {$estado}",
            ])->assertOk();
            $this->assertDatabaseHas('expedientes', ['id' => 1, 'estado' => $estado]);
        }
        $this->assertDatabaseCount('documentos_generados', 3);
        $this->assertSame(3, DocumentoGenerado::where('es_vigente', true)->sole()->version);
    }

    public function test_no_permite_editar_la_carta_tras_el_desembolso_ni_a_calidad(): void
    {
        $this->postJson('/api/expedientes/1/carta-vrin', $this->datosCarta())->assertCreated();
        DB::table('expedientes')->where('id', 1)->update(['estado' => 'POR_RENDIR']);
        $this->putJson('/api/expedientes/1/carta-vrin', [...$this->datosCarta(), 'version_actual' => 1])->assertConflict();
        $usuario = new Usuario;
        $usuario->forceFill(['id' => 2]);
        $usuario->setRelation('rolRef', new Rol(['nombre' => 'Calidad']));
        $this->actingAs($usuario);
        $this->putJson('/api/expedientes/1/carta-vrin', [...$this->datosCarta(), 'version_actual' => 1])->assertForbidden();
        $this->assertDatabaseCount('documentos_generados', 1);
    }

    public function test_archivo_con_nombre_unicode_se_visualiza_y_descarga_sin_error(): void
    {
        $ruta = storage_path('app/archivos/carta-docente.pdf');
        File::ensureDirectoryExists(dirname($ruta));
        File::put($ruta, '%PDF-1.4 carta de prueba');
        $archivo = Archivo::create([
            'expediente_id' => 1,
            'nombre_original' => 'CARTA_DOCENTE_N°047.pdf',
            'storage_path' => 'archivos/carta-docente.pdf',
            'mime' => 'application/pdf',
        ]);

        $this->get("/api/expedientes/1/archivos/{$archivo->id}")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'inline; filename=CARTA_DOCENTE_N047.pdf; filename*=utf-8\'\'CARTA_DOCENTE_N%C2%B0047.pdf');
        $this->get("/api/expedientes/1/archivos/{$archivo->id}?descargar=1")
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename=CARTA_DOCENTE_N047.pdf; filename*=utf-8\'\'CARTA_DOCENTE_N%C2%B0047.pdf');
    }

    /** @return array<string, int|string> */
    private function datosCarta(int $numero = 67): array
    {
        return [
            'numero' => $numero, 'anio' => 2026, 'fecha' => '2026-10-05',
            'ciudad' => 'Abancay', 'registro_mp_numero' => '1392-2026',
            'carta_calidad' => 'CARTA N° 015-2026-CALIDAD', 'registro_mp_calidad' => 'REG-CAL-2026',
            'asunto' => 'Solicito financiamiento para publicación de artículo', 'fecha_aceptacion' => '2026-10-02',
        ];
    }

    public function test_editar_resolucion_conserva_version_anterior_y_descarga_docx(): void
    {
        DB::table('expedientes')->where('id', 1)->update(['estado' => 'RESOLUCION_EMITIDA', 'etapa_actual' => 3]);
        DB::table('respuestas_opp')->insert([
            'expediente_id' => 1, 'disponibilidad' => 'SI', 'carta_numero' => '017-OPP',
            'carta_fecha' => '2026-10-05', 'monto_aprobado' => 1500, 'meta_presupuestal' => '017',
            'especifica_gasto' => '2.3', 'fuente_financiamiento' => 'Recursos ordinarios',
            'registro_vrin_numero' => '1538-VRIN', 'registro_vrin_fecha' => '2026-10-06', 'registrado_por' => 1,
        ]);
        DB::table('resoluciones')->insert([
            'expediente_id' => 1, 'numero' => 13, 'anio' => 2026,
            'fecha_emision' => '2026-10-07', 'estado' => 'EMITIDA', 'emitida_por' => 1,
        ]);
        $word = new PhpWord;
        $word->addSection()->addText('Resolución <<numero_resolucion>> / <<CARTA_OPP>> / <<META>>');
        IOFactory::createWriter($word, 'Word2007')->save(storage_path('app/plantillas/resolucion.docx'));
        DB::table('tipos_documento_plantilla')->insert(['id' => 2, 'codigo' => 'RESOLUCION']);
        DB::table('plantillas')->insert([
            'id' => 2, 'estado' => 'ACTIVO', 'archivo_path' => 'plantillas/resolucion.docx',
            'tokens' => json_encode(['numero_resolucion', 'CARTA_OPP', 'META']),
        ]);
        DB::table('plantilla_seleccionada')->insert([
            'modulo' => 'ARTICULOS', 'tipo_documento_id' => 2, 'plantilla_id' => 2,
        ]);
        DB::table('documentos_generados')->insert([
            'expediente_id' => 1, 'tipo' => 'RESOLUCION', 'version' => 1, 'plantilla_id' => 2,
            'datos' => json_encode([]), 'docx_path' => 'documentos/1/anterior.docx',
            'sha256' => str_repeat('0', 64), 'codigo_verificacion' => 'TESTANTERIOR',
            'es_vigente' => true, 'generado_por' => 1, 'generado_at' => now(),
        ]);

        $this->putJson('/api/expedientes/1/respuesta-opp', [
            'disponibilidad' => 'SI', 'carta_numero' => '018-OPP', 'carta_fecha' => '2026-10-08',
            'monto_aprobado' => 1500, 'meta_presupuestal' => '018', 'especifica_gasto' => '2.3',
            'fuente_financiamiento' => 'Recursos ordinarios', 'registro_vrin_numero' => '1538-VRIN',
            'registro_vrin_fecha' => '2026-10-08', 'resolucion_numero' => 13,
            'resolucion_anio' => 2026, 'resolucion_fecha_emision' => '2026-10-09',
            'resolucion_carta_especialista_investigacion' => 'CARTA N° 044-2026',
            'resolucion_fecha_carta_especialista_investigacion' => '2026-10-08',
        ])->assertOk();

        $respuesta = $this->putJson('/api/expedientes/1/resolucion', [
            'numero' => 13, 'anio' => 2026, 'fecha_emision' => '2026-10-09',
            'carta_especialista_investigacion' => 'CARTA N° 044-2026',
            'fecha_carta_especialista_investigacion' => '2026-10-08',
        ]);
        $respuesta->assertOk()->assertJsonPath('documento_generado.version', 2);
        $this->assertDatabaseHas('resoluciones', ['expediente_id' => 1, 'carta_especialista_investigacion' => 'CARTA N° 044-2026']);
        $this->assertSame('2026-10-08', Resolucion::findOrFail(1)->fecha_carta_especialista_investigacion->format('Y-m-d'));
        $this->assertDatabaseHas('documentos_generados', ['expediente_id' => 1, 'tipo' => 'RESOLUCION', 'version' => 1, 'es_vigente' => false]);
        $this->assertDatabaseHas('documentos_generados', ['expediente_id' => 1, 'tipo' => 'RESOLUCION', 'version' => 2, 'es_vigente' => true]);
        $this->assertDatabaseHas('resoluciones', ['expediente_id' => 1, 'fecha_emision' => '2026-10-09']);

        $documentoId = $respuesta->json('documento_generado.id');
        $this->get("/api/expedientes/1/documentos/{$documentoId}?formato=docx")
            ->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    }

    private function textoDocumentoWord(string $contenido): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'carta-genero-');
        try {
            File::put($ruta, $contenido);
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($ruta));
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();
            $this->assertIsString($xml);

            return $xml;
        } finally {
            File::delete($ruta);
        }
    }

    private function crearDatos(): void
    {
        DB::table('docentes')->insert([
            'id' => 1, 'nombres' => 'Docente', 'apellido_paterno' => 'Prueba', 'apellido_materno' => 'Ejemplo',
            'genero' => 'MASCULINO', 'grado' => 'Dr.', 'escuela_id' => 1,
        ]);
        DB::table('facultades')->insert(['id' => 1, 'nombre' => 'Facultad de prueba']);
        DB::table('escuelas')->insert(['id' => 1, 'nombre' => 'Escuela de prueba', 'facultad_id' => 1]);
        foreach ([1, 2] as $id) {
            DB::table('expedientes')->insert([
                'id' => $id, 'docente_id' => 1, 'escuela_id' => 1, 'grado' => 'Dr.',
                'carta_docente_numero' => '017-2026', 'carta_docente_fecha' => '2026-10-01',
                'estado' => 'VALIDADO_CALIDAD', 'etapa_actual' => 1, 'documentos_completos' => true,
            ]);
            DB::table('expediente_articulos')->insert([
                'expediente_id' => $id, 'titulo' => 'Artículo de prueba', 'revista' => 'Revista de prueba',
                'base_indexadora' => 'Scopus', 'cuartil' => 'Q1', 'monto_solicitado' => 1500,
            ]);
        }

        $word = new PhpWord;
        $word->addSection()->addText('Carta <<NUMERO_CARTA_VRIN>> / Registro <<REGISTRO_MESA_PARTES>> / <<ASUNTO_CARTA>> / <<FECHA_ACEPTACION>> / <<GENERO>> docente');
        IOFactory::createWriter($word, 'Word2007')->save(storage_path('app/plantillas/carta.docx'));
        foreach ([1, 2] as $id) {
            DB::table('cartas_opinion_tecnica')->insert([
                'expediente_id' => $id, 'codigo' => '015-2026-CALIDAD',
                'tipo' => 'FAVORABLE', 'numero' => 15, 'anio' => 2026,
                'fecha' => '2026-10-09', 'serie' => 'CALIDAD',
            ]);
            DB::table('validaciones_calidad')->insert([
                'expediente_id' => $id, 'resultado' => 'CUMPLE',
                'opinion_tipo' => 'FAVORABLE', 'checklist' => '{}',
            ]);
        }
        DB::table('tipos_documento_plantilla')->insert(['id' => 1, 'codigo' => 'CARTA']);
        DB::table('plantillas')->insert([
            'id' => 1, 'estado' => 'ACTIVO', 'archivo_path' => 'plantillas/carta.docx',
            'tokens' => json_encode(['NUMERO_CARTA_VRIN', 'REGISTRO_MESA_PARTES', 'ASUNTO_CARTA', 'FECHA_ACEPTACION', 'GENERO']),
        ]);
        DB::table('plantilla_seleccionada')->insert([
            'modulo' => 'ARTICULOS', 'tipo_documento_id' => 1, 'plantilla_id' => 1,
        ]);
    }

    /** Esquema mínimo del flujo; conserva NOT NULL y UNIQUE del código exigidos por MySQL. */
    private function crearEsquema(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE docentes (
                id INTEGER PRIMARY KEY, nombres TEXT, apellido_paterno TEXT, apellido_materno TEXT,
                genero TEXT, grado TEXT, tipo_contrato TEXT, escuela_id INTEGER, deleted_at TEXT
            );
            CREATE TABLE facultades (id INTEGER PRIMARY KEY, nombre TEXT);
            CREATE TABLE escuelas (id INTEGER PRIMARY KEY, nombre TEXT, facultad_id INTEGER);
            CREATE TABLE expedientes (
                id INTEGER PRIMARY KEY, docente_id INTEGER, escuela_id INTEGER, grado TEXT, tipo_contrato TEXT,
                carta_docente_numero TEXT, carta_docente_registro_numero TEXT, carta_docente_registro_fecha TEXT,
                carta_docente_fecha TEXT, registro_mp_numero TEXT,
                estado TEXT, etapa_actual INTEGER, documentos_completos INTEGER, resolucion_borrador TEXT, cerrado_at TEXT,
                created_at TEXT, updated_at TEXT, deleted_at TEXT
            );
            CREATE TABLE expediente_articulos (
                expediente_id INTEGER PRIMARY KEY, titulo TEXT, revista TEXT,
                base_indexadora TEXT, bases_indexadoras TEXT, cuartil TEXT, monto_solicitado NUMERIC, doi TEXT, fecha_aceptacion TEXT, updated_at TEXT
            );
            CREATE TABLE validaciones_calidad (
                expediente_id INTEGER PRIMARY KEY, resultado TEXT, opinion_tipo TEXT, checklist TEXT,
                editorial_revista TEXT, etapa_revision TEXT,
                observacion TEXT, validado_por INTEGER, validado_at TEXT
            );
            CREATE TABLE observaciones (
                id INTEGER PRIMARY KEY AUTOINCREMENT, expediente_id INTEGER, etapa INTEGER,
                origen TEXT, texto TEXT, resuelta_at TEXT, creada_por INTEGER, created_at TEXT
            );
            CREATE TABLE cartas_opinion_tecnica (
                id INTEGER PRIMARY KEY AUTOINCREMENT, expediente_id INTEGER, codigo TEXT, tipo TEXT,
                es_vigente INTEGER DEFAULT 1, numero INTEGER,
                anio INTEGER, fecha TEXT, serie TEXT, destinatario TEXT, cargo_destinatario TEXT,
                saludo_destinatario TEXT, firmante TEXT, cargo_firmante TEXT, generado_por INTEGER,
                created_at TEXT, updated_at TEXT
            );
            CREATE TABLE cartas_vrin (
                expediente_id INTEGER PRIMARY KEY, numero INTEGER, anio INTEGER, fecha TEXT,
                ciudad TEXT, asunto TEXT, carta_calidad TEXT, registro_mp_calidad TEXT,
                estado TEXT, emitida_por INTEGER, created_at TEXT, updated_at TEXT,
                UNIQUE (anio, numero)
            );
            CREATE TABLE respuestas_opp (
                expediente_id INTEGER PRIMARY KEY, disponibilidad TEXT, carta_numero TEXT, carta_fecha TEXT,
                monto_aprobado NUMERIC, meta_presupuestal TEXT, especifica_gasto TEXT,
                fuente_financiamiento TEXT, registro_vrin_numero TEXT, registro_vrin_fecha TEXT,
                registrado_por INTEGER, created_at TEXT, updated_at TEXT
            );
            CREATE TABLE resoluciones (expediente_id INTEGER PRIMARY KEY, numero INTEGER, anio INTEGER, fecha_emision TEXT, carta_especialista_investigacion TEXT, fecha_carta_especialista_investigacion TEXT, estado TEXT, emitida_por INTEGER, created_at TEXT, updated_at TEXT);
            CREATE TABLE tipos_documento_plantilla (id INTEGER PRIMARY KEY, codigo TEXT);
            CREATE TABLE plantillas (id INTEGER PRIMARY KEY, estado TEXT, archivo_path TEXT, tokens TEXT, deleted_at TEXT);
            CREATE TABLE plantilla_seleccionada (
                modulo TEXT, tipo_documento_id INTEGER, plantilla_id INTEGER,
                PRIMARY KEY (modulo, tipo_documento_id)
            );
            CREATE TABLE documentos_generados (
                id INTEGER PRIMARY KEY AUTOINCREMENT, expediente_id INTEGER NOT NULL, tipo TEXT NOT NULL,
                version INTEGER NOT NULL, plantilla_id INTEGER NOT NULL, datos TEXT NOT NULL,
                docx_path TEXT NOT NULL, pdf_path TEXT, sha256 TEXT NOT NULL,
                codigo_verificacion VARCHAR(12) NOT NULL UNIQUE CHECK (length(codigo_verificacion) <= 12),
                es_vigente INTEGER NOT NULL, generado_por INTEGER NOT NULL, generado_at TEXT NOT NULL,
                created_at TEXT, UNIQUE (expediente_id, tipo, version)
            );
            CREATE TABLE archivos (
                id INTEGER PRIMARY KEY AUTOINCREMENT, expediente_id INTEGER NOT NULL,
                nombre_original TEXT NOT NULL, storage_path TEXT NOT NULL, mime TEXT,
                created_at TEXT, deleted_at TEXT
            );
            CREATE TABLE auditoria (
                id INTEGER PRIMARY KEY AUTOINCREMENT, expediente_id INTEGER, usuario_id INTEGER,
                accion TEXT, entidad TEXT, entidad_id INTEGER, antes TEXT, despues TEXT, ip TEXT, created_at TEXT
            );
            SQL);
    }
}
