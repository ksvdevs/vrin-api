<?php

namespace Tests\Feature;

use App\Events\EstadoCambiado;
use App\Models\Rol;
use App\Models\Usuario;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class RendicionPaso4Test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        DB::unprepared(<<<'SQL'
            CREATE TABLE expedientes (id INTEGER PRIMARY KEY, estado TEXT, etapa_actual INTEGER,
                cerrado_at TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT);
            CREATE TABLE archivos (id INTEGER PRIMARY KEY, expediente_id INTEGER, etapa INTEGER,
                tipo TEXT, subido_por INTEGER, nombre_original TEXT, storage_path TEXT,
                mime TEXT, tamano_bytes INTEGER, sha256 TEXT, deleted_at TEXT, created_at TEXT);
            CREATE TABLE rendiciones (expediente_id INTEGER PRIMARY KEY, fecha_desembolso TEXT,
                monto_desembolsado NUMERIC, fecha_limite TEXT, fecha_informe TEXT,
                estado TEXT CHECK (estado IN ('BORRADOR', 'CERRADA')),
                con_retraso INTEGER, cerrada_por INTEGER, cerrada_at TEXT,
                created_at TEXT, updated_at TEXT);
            CREATE TABLE expediente_articulos (expediente_id INTEGER PRIMARY KEY, doi TEXT, updated_at TEXT);
            CREATE TABLE observaciones (id INTEGER PRIMARY KEY, expediente_id INTEGER, etapa INTEGER,
                origen TEXT, texto TEXT, resuelta_at TEXT, creada_por INTEGER, created_at TEXT);
            CREATE TABLE auditoria (id INTEGER PRIMARY KEY, expediente_id INTEGER, usuario_id INTEGER,
                accion TEXT, entidad TEXT, entidad_id INTEGER, antes TEXT, despues TEXT, ip TEXT,
                created_at TEXT);
            SQL);
        DB::table('expedientes')->insert([
            ['id' => 1, 'estado' => 'POR_RENDIR'],
            ['id' => 2, 'estado' => 'RENDIDO'],
        ]);
        DB::table('expediente_articulos')->insert(['expediente_id' => 1, 'doi' => null]);
        DB::table('archivos')->insert([
            ['id' => 10, 'expediente_id' => 1, 'tipo' => 'COMPROBANTE_RENDICION'],
            ['id' => 11, 'expediente_id' => 1, 'tipo' => 'CARTA_DOCENTE'],
            ['id' => 12, 'expediente_id' => 2, 'tipo' => 'COMPROBANTE_RENDICION'],
        ]);

        $usuario = new Usuario;
        $usuario->forceFill(['id' => 1, 'nombres' => 'Usuario', 'apellidos' => 'Prueba']);
        $usuario->setRelation('rolRef', new Rol(['nombre' => 'Administrador General']));
        $this->actingAs($usuario);
    }

    public function test_retirar_comprobante_usa_baja_logica_y_solo_permite_rendiciones_abiertas(): void
    {
        $this->deleteJson('/api/expedientes/1/archivos/10')->assertNoContent();
        $this->assertNotNull(DB::table('archivos')->where('id', 10)->value('deleted_at'));

        $this->deleteJson('/api/expedientes/1/archivos/11')->assertNotFound();
        $this->assertNull(DB::table('archivos')->where('id', 11)->value('deleted_at'));

        $this->deleteJson('/api/expedientes/2/archivos/12')->assertStatus(409);
        $this->assertNull(DB::table('archivos')->where('id', 12)->value('deleted_at'));
    }

    public function test_desembolso_exige_un_monto_positivo(): void
    {
        DB::table('expedientes')->where('id', 1)->update(['estado' => 'RESOLUCION_EMITIDA']);

        $this->postJson('/api/expedientes/1/rendicion/desembolso', [
            'fecha_desembolso' => '2026-10-07',
        ])->assertUnprocessable()->assertJsonValidationErrors('monto_desembolsado');

        $this->postJson('/api/expedientes/1/rendicion/desembolso', [
            'fecha_desembolso' => '2026-10-07',
            'monto_desembolsado' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors('monto_desembolsado');
    }

    public function test_corrige_fecha_y_monto_y_recalcula_el_plazo_con_auditoria(): void
    {
        Carbon::setTestNow('2026-11-20');
        try {
            DB::table('rendiciones')->insert([
                'expediente_id' => 1, 'fecha_desembolso' => '2026-10-07',
                'monto_desembolsado' => 1500, 'fecha_limite' => '2026-12-30', 'estado' => 'BORRADOR',
            ]);

            $secretaria = new Usuario;
            $secretaria->forceFill(['id' => 2]);
            $secretaria->setRelation('rolRef', new Rol(['nombre' => 'Secretaría']));
            $this->actingAs($secretaria);

            $this->putJson('/api/expedientes/1/rendicion/desembolso', [
                'fecha_desembolso' => '2026-10-08', 'monto_desembolsado' => 1750.50,
            ])->assertOk()->assertJsonPath('estado', 'POR_RENDIR');

            $this->assertDatabaseHas('rendiciones', [
                'expediente_id' => 1, 'fecha_desembolso' => '2026-10-08 00:00:00',
                'monto_desembolsado' => 1750.50, 'fecha_limite' => '2026-12-31 00:00:00',
            ]);
            $auditoria = DB::table('auditoria')->where('accion', 'rendicion.desembolso_actualizado')->first();
            $this->assertNotNull($auditoria);
            $this->assertSame('2026-10-07', json_decode($auditoria->antes, true)['fecha_desembolso']);
            $this->assertSame('2026-12-31', json_decode($auditoria->despues, true)['fecha_limite']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_corrige_un_desembolso_vencido_y_reabre_el_plazo(): void
    {
        Carbon::setTestNow('2026-11-20');
        try {
            DB::table('expedientes')->where('id', 1)->update(['estado' => 'RENDICION_VENCIDA']);
            DB::table('rendiciones')->insert([
                'expediente_id' => 1, 'fecha_desembolso' => '2026-08-26',
                'monto_desembolsado' => 1000, 'fecha_limite' => '2026-11-19', 'estado' => 'BORRADOR',
            ]);
            DB::table('observaciones')->insert([
                'expediente_id' => 1, 'etapa' => 4, 'origen' => 'SISTEMA',
                'texto' => 'Plazo vencido', 'resuelta_at' => null,
            ]);

            $this->putJson('/api/expedientes/1/rendicion/desembolso', [
                'fecha_desembolso' => '2026-11-20', 'monto_desembolsado' => 1000,
            ])->assertOk()->assertJsonPath('estado', 'POR_RENDIR');

            $this->assertDatabaseHas('expedientes', ['id' => 1, 'estado' => 'POR_RENDIR']);
            $this->assertNotNull(DB::table('observaciones')->where('expediente_id', 1)->value('resuelta_at'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_la_fecha_corregida_puede_marcar_la_rendicion_como_vencida(): void
    {
        Carbon::setTestNow('2026-11-20');
        try {
            DB::table('rendiciones')->insert([
                'expediente_id' => 1, 'fecha_desembolso' => '2026-10-07',
                'monto_desembolsado' => 1500, 'fecha_limite' => '2026-12-30', 'estado' => 'BORRADOR',
            ]);

            $this->putJson('/api/expedientes/1/rendicion/desembolso', [
                'fecha_desembolso' => '2026-01-01', 'monto_desembolsado' => 1500,
            ])->assertOk()->assertJsonPath('estado', 'RENDICION_VENCIDA');

            $this->assertDatabaseHas('expedientes', ['id' => 1, 'estado' => 'RENDICION_VENCIDA']);
            $this->assertDatabaseHas('observaciones', [
                'expediente_id' => 1, 'etapa' => 4, 'origen' => 'SISTEMA',
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_calidad_y_rendiciones_cerradas_no_pueden_cambiar_el_desembolso(): void
    {
        DB::table('rendiciones')->insert([
            'expediente_id' => 1, 'fecha_desembolso' => '2026-10-07',
            'monto_desembolsado' => 1500, 'fecha_limite' => '2026-12-30', 'estado' => 'BORRADOR',
        ]);
        DB::table('rendiciones')->insert([
            'expediente_id' => 2, 'fecha_desembolso' => '2026-10-07',
            'monto_desembolsado' => 1500, 'fecha_limite' => '2026-12-30', 'estado' => 'CERRADA',
        ]);

        $payload = ['fecha_desembolso' => '2026-10-08', 'monto_desembolsado' => 2000];
        $this->putJson('/api/expedientes/2/rendicion/desembolso', $payload)->assertStatus(409);

        $calidad = new Usuario;
        $calidad->forceFill(['id' => 2]);
        $calidad->setRelation('rolRef', new Rol(['nombre' => 'Calidad']));
        $this->actingAs($calidad);
        $this->putJson('/api/expedientes/1/rendicion/desembolso', $payload)->assertForbidden();
        $this->assertDatabaseHas('rendiciones', ['expediente_id' => 1, 'monto_desembolsado' => 1500]);
    }

    public function test_comprobante_debe_ser_pdf_jpg_o_png_y_requiere_desembolso_registrado(): void
    {
        $this->postJson('/api/expedientes/1/archivos', [
            'tipo' => 'COMPROBANTE_RENDICION',
            'archivo' => UploadedFile::fake()->create('comprobante.docx', 10),
        ])->assertUnprocessable()->assertJsonValidationErrors('archivo');

        $this->postJson('/api/expedientes/1/archivos', [
            'tipo' => 'COMPROBANTE_RENDICION',
            'archivo' => UploadedFile::fake()->create('comprobante.jpg', 10, 'text/plain'),
        ])->assertUnprocessable()->assertJsonValidationErrors('archivo');

        DB::table('expedientes')->where('id', 1)->update(['estado' => 'RESOLUCION_EMITIDA']);
        $this->postJson('/api/expedientes/1/archivos', [
            'tipo' => 'COMPROBANTE_RENDICION',
            'archivo' => UploadedFile::fake()->create('comprobante.pdf', 10, 'application/pdf'),
        ])->assertStatus(409);
    }

    public function test_un_expediente_rendido_no_admite_cambios_pero_admin_puede_retirarlo(): void
    {
        $this->postJson('/api/expedientes/2/archivos', [
            'tipo' => 'COMPROBANTE_RENDICION',
            'archivo' => UploadedFile::fake()->create('comprobante.pdf', 10, 'application/pdf'),
        ])->assertStatus(409);

        $this->patchJson('/api/expedientes/2/rendicion/fecha-limite', [
            'fecha_limite' => '2027-01-01',
        ])->assertStatus(409);

        $this->postJson('/api/expedientes/2/rendicion/doi', [
            'doi' => '10.1234/prueba',
        ])->assertStatus(409);

        $this->deleteJson('/api/expedientes/2')->assertNoContent();
        $this->assertNotNull(DB::table('expedientes')->where('id', 2)->value('deleted_at'));
        $this->assertDatabaseHas('archivos', ['id' => 12, 'expediente_id' => 2]);
    }

    public function test_secretaria_no_puede_retirar_un_expediente_rendido(): void
    {
        $secretaria = new Usuario;
        $secretaria->forceFill(['id' => 2, 'nombres' => 'Secretaria', 'apellidos' => 'Prueba']);
        $secretaria->setRelation('rolRef', new Rol(['nombre' => 'Secretaría']));
        $this->actingAs($secretaria);

        $this->deleteJson('/api/expedientes/2')
            ->assertForbidden();
        $this->assertNull(DB::table('expedientes')->where('id', 2)->value('deleted_at'));
    }

    public function test_la_carta_docente_no_se_reemplaza_despues_de_validacion(): void
    {
        DB::table('expedientes')->where('id', 1)->update(['estado' => 'VALIDADO_CALIDAD']);

        $this->postJson('/api/expedientes/1/archivos', [
            'tipo' => 'CARTA_DOCENTE',
            'archivo' => UploadedFile::fake()->create('carta.pdf', 10, 'application/pdf'),
        ])->assertStatus(409);

        $this->assertSame(1, DB::table('archivos')->where('expediente_id', 1)->where('tipo', 'CARTA_DOCENTE')->count());
    }

    public function test_los_datos_de_la_solicitud_no_se_editan_despues_de_generar_la_carta(): void
    {
        DB::unprepared('CREATE TABLE docentes (id INTEGER PRIMARY KEY); CREATE TABLE facultades (id INTEGER PRIMARY KEY);');
        DB::table('docentes')->insert(['id' => 1]);
        DB::table('facultades')->insert(['id' => 1]);
        DB::table('expedientes')->where('id', 1)->update(['estado' => 'EN_ESPERA_OPP']);

        $datos = [
            'carta_docente_numero' => '001-2026',
            'carta_docente_registro_numero' => '1392-2026',
            'carta_docente_registro_fecha' => '2026-10-09',
            'carta_docente_fecha' => '2026-10-09',
            'docente_id' => 1,
            'facultad_id' => 1,
            'titulo' => 'Artículo de prueba',
            'revista' => 'Revista de prueba',
            'base_indexadora' => 'Scopus',
            'cuartil' => 'Q1',
            'monto_solicitado' => 100,
            'documentos_completos' => true,
        ];

        $this->putJson('/api/expedientes/1', $datos)->assertStatus(409);
        $this->putJson('/api/expedientes/2', $datos)->assertStatus(409);
    }

    public function test_registra_desembolso_y_permite_cerrar_la_rendicion(): void
    {
        Event::fake([EstadoCambiado::class]);
        DB::table('expedientes')->where('id', 1)->update([
            'estado' => 'RESOLUCION_EMITIDA', 'etapa_actual' => 3,
        ]);

        $this->postJson('/api/expedientes/1/rendicion/desembolso', [
            'fecha_desembolso' => '2026-10-07',
            'monto_desembolsado' => 1500.75,
        ])->assertCreated()->assertJsonPath('estado', 'POR_RENDIR');
        $this->assertDatabaseHas('rendiciones', [
            'expediente_id' => 1,
            'monto_desembolsado' => 1500.75,
            'estado' => 'BORRADOR',
        ]);

        $this->postJson('/api/expedientes/1/rendicion/cerrar', [
            'fecha_informe' => '2027-01-07',
        ])->assertUnprocessable()->assertJsonValidationErrors('doi');

        $this->postJson('/api/expedientes/1/rendicion/cerrar', [
            'fecha_informe' => '2027-01-07',
            'doi' => '   ',
        ])->assertUnprocessable()->assertJsonValidationErrors('doi');
        $this->assertDatabaseHas('rendiciones', ['expediente_id' => 1, 'estado' => 'BORRADOR']);

        $this->postJson('/api/expedientes/1/rendicion/cerrar', [
            'fecha_informe' => '2026-10-06',
        ])->assertUnprocessable()->assertJsonValidationErrors('fecha_informe');

        $this->postJson('/api/expedientes/1/rendicion/cerrar', [
            'fecha_informe' => '2027-01-07',
            'doi' => str_repeat('x', 256),
        ])->assertUnprocessable()->assertJsonValidationErrors('doi');
        $this->assertDatabaseHas('rendiciones', ['expediente_id' => 1, 'estado' => 'BORRADOR']);

        $this->postJson('/api/expedientes/1/rendicion/cerrar', [
            'fecha_informe' => '2027-01-07',
            'doi' => '10.1234/articulo.2026',
        ])->assertOk()->assertJsonPath('estado', 'RENDIDO')
            ->assertJsonPath('rendicion.estado', 'CERRADA');
        $this->assertDatabaseHas('rendiciones', [
            'expediente_id' => 1,
            'estado' => 'CERRADA',
        ]);
        $this->assertDatabaseHas('expediente_articulos', ['expediente_id' => 1, 'doi' => '10.1234/articulo.2026']);
        $this->postJson('/api/expedientes/1/rendicion/cerrar', [
            'fecha_informe' => '2027-01-07',
        ])->assertStatus(409);
    }

    public function test_sube_visualiza_y_retira_comprobantes_pdf_jpg_y_png_sin_borrarlos_fisicamente(): void
    {
        $raiz = storage_path('framework/testing');
        $almacen = $raiz.'/rendicion-'.Str::uuid();
        File::ensureDirectoryExists($almacen);
        $this->app->useStoragePath($almacen);

        try {
            $comprobantes = [
                [UploadedFile::fake()->create('pago.pdf', 10, 'application/pdf'), 'application/pdf'],
                [UploadedFile::fake()->image('pago.jpg'), 'image/jpeg'],
                [UploadedFile::fake()->image('pago.png'), 'image/png'],
            ];

            foreach ($comprobantes as [$archivo, $mime]) {
                $respuesta = $this->postJson('/api/expedientes/1/archivos', [
                    'tipo' => 'COMPROBANTE_RENDICION',
                    'etapa' => 4,
                    'archivo' => $archivo,
                ])->assertCreated()->assertJsonPath('tipo', 'COMPROBANTE_RENDICION')->assertJsonPath('mime', $mime);

                $id = $respuesta->json('id');
                $ruta = DB::table('archivos')->where('id', $id)->value('storage_path');
                $this->assertFileExists(storage_path('app/'.$ruta));
                $this->get('/api/expedientes/1/archivos/'.$id)
                    ->assertOk()->assertHeader('Content-Type', $mime);

                $this->deleteJson('/api/expedientes/1/archivos/'.$id)->assertNoContent();
                $this->get('/api/expedientes/1/archivos/'.$id)->assertNotFound();
                $this->assertFileExists(storage_path('app/'.$ruta));
            }
        } finally {
            $rutaBase = realpath($raiz);
            $rutaAlmacen = realpath($almacen);
            if ($rutaBase !== false && $rutaAlmacen !== false
                && str_starts_with($rutaAlmacen, $rutaBase.DIRECTORY_SEPARATOR)) {
                File::deleteDirectory($rutaAlmacen);
            }
        }
    }
}
