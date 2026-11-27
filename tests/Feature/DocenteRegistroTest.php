<?php

namespace Tests\Feature;

use App\Models\Expediente;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DocenteRegistroTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::unprepared(<<<'SQL'
            CREATE TABLE facultades (id INTEGER PRIMARY KEY, nombre TEXT, deleted_at TEXT);
            CREATE TABLE escuelas (id INTEGER PRIMARY KEY, facultad_id INTEGER, deleted_at TEXT);
            CREATE TABLE docentes (id INTEGER PRIMARY KEY AUTOINCREMENT, dni TEXT UNIQUE, nombres TEXT,
                apellido_paterno TEXT, apellido_materno TEXT, genero TEXT, celular TEXT,
                grado TEXT, tipo_contrato TEXT, categoria TEXT, escuela_id INTEGER, email TEXT, activo INTEGER,
                created_at TEXT, updated_at TEXT, deleted_at TEXT);
            CREATE TABLE docentes_historicos (id INTEGER PRIMARY KEY, dni TEXT, nombres TEXT,
                apellido_paterno TEXT, apellido_materno TEXT, genero TEXT, celular TEXT,
                grado TEXT, tipo_contrato TEXT, categoria TEXT, escuela_id INTEGER, email TEXT, activo INTEGER,
                created_at TEXT, updated_at TEXT, deleted_at TEXT);
            CREATE TABLE expedientes (id INTEGER PRIMARY KEY, docente_id INTEGER, deleted_at TEXT,
                FOREIGN KEY (docente_id) REFERENCES docentes_historicos(id) ON DELETE RESTRICT);
            SQL);
        DB::table('facultades')->insert(['id' => 1, 'nombre' => 'Ingeniería']);
        DB::table('escuelas')->insert(['id' => 1, 'facultad_id' => 1]);

        $usuario = new Usuario;
        $usuario->forceFill(['id' => 1]);
        $usuario->setRelation('rolRef', new Rol(['nombre' => 'Administrador General']));
        $this->actingAs($usuario);
    }

    public function test_registra_y_actualiza_genero_y_celular(): void
    {
        $datos = [
            'dni' => '98712345',
            'nombres' => 'María',
            'apellido_paterno' => 'Quispe',
            'genero' => 'FEMENINO',
            'celular' => '987123456',
            'grado' => 'Dra.',
            'categoria' => 'ORDINARIO_AUXILIAR',
            'escuela_id' => 1,
            'email' => 'maria@example.com',
            'activo' => false,
        ];

        $this->postJson('/api/docentes', $datos)
            ->assertCreated()
            ->assertJsonPath('genero', 'FEMENINO')
            ->assertJsonPath('celular', '987123456')
            ->assertJsonPath('categoria', 'ORDINARIO_AUXILIAR')
            ->assertJsonPath('tipo_contrato', 'NOMBRADO')
            ->assertJsonPath('activo', false);

        $this->putJson('/api/docentes/1', [...$datos, 'genero' => 'OTRO', 'celular' => null, 'categoria' => 'CONTRATADO', 'activo' => true])
            ->assertOk()
            ->assertJsonPath('genero', 'OTRO')
            ->assertJsonPath('celular', null)
            ->assertJsonPath('tipo_contrato', 'CONTRATADO')
            ->assertJsonPath('activo', true);

        $this->assertDatabaseHas('docentes', ['id' => 1, 'genero' => 'OTRO', 'celular' => null, 'categoria' => 'CONTRATADO']);
    }

    public function test_guarda_nombres_de_docentes_con_mayuscula_inicial_y_conserva_la_enie(): void
    {
        $personas = [
            ['WILMER', 'REAÑO', 'SANCHEZ', 'Wilmer', 'ReaÑo', 'Sanchez'],
            ['DANILO', 'SAAVEDRA', 'ORE', 'Danilo', 'Saavedra', 'Ore'],
            ['franKLIN', 'LOZANO', 'CUSI', 'Franklin', 'Lozano', 'Cusi'],
        ];

        foreach ($personas as $indice => [$nombres, $paterno, $materno, $esperadoNombre, $esperadoPaterno, $esperadoMaterno]) {
            $id = $indice + 1;
            $this->postJson('/api/docentes', [
                'dni' => '7710014'.$id,
                'nombres' => "  {$nombres}  ",
                'apellido_paterno' => $paterno,
                'apellido_materno' => $materno,
                'genero' => 'MASCULINO',
                'grado' => 'Dr.',
                'categoria' => 'CONTRATADO',
                'escuela_id' => 1,
                'email' => "docente{$id}@example.com",
                'activo' => true,
            ])->assertCreated()
                ->assertJsonPath('nombres', $esperadoNombre)
                ->assertJsonPath('apellido_paterno', $esperadoPaterno)
                ->assertJsonPath('apellido_materno', $esperadoMaterno);

            $this->assertDatabaseHas('docentes_historicos', [
                'id' => $id,
                'nombres' => $esperadoNombre,
                'apellido_paterno' => $esperadoPaterno,
                'apellido_materno' => $esperadoMaterno,
            ]);
        }
    }

    public function test_normaliza_los_nombres_ya_existentes_en_catalogo_e_historial(): void
    {
        DB::table('docentes')->insert([
            'id' => 1, 'dni' => '77100141', 'nombres' => 'WILMER',
            'apellido_paterno' => 'REAÑO', 'apellido_materno' => 'SANCHEZ',
        ]);
        DB::table('docentes_historicos')->insert([
            'id' => 1, 'dni' => '77100141', 'nombres' => 'WILMER',
            'apellido_paterno' => 'REAÑO', 'apellido_materno' => 'SANCHEZ',
        ]);

        $migracion = require database_path('migrations/2026_11_23_171505_normalize_docente_names_in_catalog.php');
        $migracion->up();

        foreach (['docentes', 'docentes_historicos'] as $tabla) {
            $this->assertDatabaseHas($tabla, [
                'id' => 1, 'nombres' => 'Wilmer',
                'apellido_paterno' => 'ReaÑo', 'apellido_materno' => 'Sanchez',
            ]);
        }
    }

    public function test_exige_genero_y_valida_celular_en_el_registro(): void
    {
        $this->postJson('/api/docentes', [
            'dni' => '98712345',
            'nombres' => 'María',
            'apellido_paterno' => 'Quispe',
            'celular' => '12345',
            'grado' => 'Dra.',
            'categoria' => 'ORDINARIO_AUXILIAR',
            'escuela_id' => 1,
        ])->assertUnprocessable()->assertJsonValidationErrors(['genero', 'celular', 'email', 'activo']);

        $this->assertDatabaseCount('docentes', 0);
    }

    public function test_no_permite_repetir_el_correo_al_registrar_o_editar(): void
    {
        $datos = [
            'dni' => '98712345', 'nombres' => 'Maria', 'apellido_paterno' => 'Quispe',
            'genero' => 'FEMENINO', 'grado' => 'Dra.', 'categoria' => 'CONTRATADO',
            'escuela_id' => 1, 'email' => 'maria@example.com', 'activo' => true,
        ];

        $this->postJson('/api/docentes', $datos)->assertCreated();
        $this->postJson('/api/docentes', [
            ...$datos, 'dni' => '98712346', 'email' => '  MARIA@EXAMPLE.COM  ',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('email')
            ->assertJsonPath('errors.email.0', 'Este correo electrónico ya está registrado por otro docente.');
        $this->assertDatabaseCount('docentes', 1);

        $otrosDatos = [...$datos, 'dni' => '98712346', 'email' => 'otra@example.com'];
        $this->postJson('/api/docentes', $otrosDatos)->assertCreated();
        $this->putJson('/api/docentes/2', [...$otrosDatos, 'email' => 'MARIA@EXAMPLE.COM'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->putJson('/api/docentes/1', [...$datos, 'nombres' => 'Maria Elena'])
            ->assertOk()->assertJsonPath('email', 'maria@example.com');
        $this->assertDatabaseHas('docentes', ['id' => 2, 'email' => 'otra@example.com']);
    }

    public function test_permite_editar_otro_dato_de_un_docente_con_correo_previamente_duplicado(): void
    {
        DB::table('docentes')->insert([
            ['id' => 1, 'dni' => '98712345', 'nombres' => 'Maria', 'apellido_paterno' => 'Quispe', 'email' => 'compartido@example.com', 'escuela_id' => 1, 'activo' => 1],
            ['id' => 2, 'dni' => '98712346', 'nombres' => 'Elena', 'apellido_paterno' => 'Rojas', 'email' => 'compartido@example.com', 'escuela_id' => 1, 'activo' => 1],
        ]);

        $this->putJson('/api/docentes/1', [
            'dni' => '98712345', 'nombres' => 'Maria Elena', 'apellido_paterno' => 'Quispe',
            'genero' => 'FEMENINO', 'grado' => 'Dra.', 'categoria' => 'CONTRATADO',
            'escuela_id' => 1, 'email' => 'COMPARTIDO@EXAMPLE.COM', 'activo' => true,
        ])->assertOk()->assertJsonPath('email', 'compartido@example.com');
    }

    public function test_consulta_dni_y_completa_los_datos_si_no_esta_registrado(): void
    {
        config(['services.apisperu.token' => 'token-prueba']);
        Http::fake(['dniruc.apisperu.com/*' => Http::response([
            'success' => true,
            'nombres' => 'MARÍA ELENA',
            'apellidoPaterno' => 'REAÑO',
            'apellidoMaterno' => 'SANCHEZ',
        ])]);

        $this->getJson('/api/docentes/consultar-dni?dni=77100148')
            ->assertOk()
            ->assertJsonPath('registrado', false)
            ->assertJsonPath('datos.nombres', 'María Elena')
            ->assertJsonPath('datos.apellido_paterno', 'ReaÑo')
            ->assertJsonPath('datos.apellido_materno', 'Sanchez');

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/api/v1/dni/77100148')
            && str_contains($request->url(), 'token=token-prueba'));
    }

    public function test_dni_registrado_no_consulta_el_servicio_externo(): void
    {
        DB::table('docentes')->insert([
            'id' => 1, 'dni' => '77100148', 'nombres' => 'Maria', 'apellido_paterno' => 'Quispe',
            'escuela_id' => 1, 'activo' => 1,
        ]);
        Http::fake();

        $this->getJson('/api/docentes/consultar-dni?dni=77100148')
            ->assertOk()
            ->assertJsonPath('registrado', true)
            ->assertJsonPath('message', 'Docente ya registrado');
        $this->postJson('/api/docentes', [
            'dni' => '77100148', 'nombres' => 'Otra persona',
            'apellido_paterno' => 'Quispe', 'genero' => 'FEMENINO',
            'grado' => 'Dra.', 'categoria' => 'CONTRATADO',
            'escuela_id' => 1, 'email' => 'otra@example.com', 'activo' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('dni');
        Http::assertNothingSent();
    }

    public function test_permite_registrar_de_nuevo_un_docente_eliminado(): void
    {
        DB::table('docentes')->insert([
            'id' => 1, 'dni' => '77100148', 'nombres' => 'Nombre anterior',
            'apellido_paterno' => 'Anterior', 'escuela_id' => 1, 'activo' => 0,
            'created_at' => '2025-01-01 00:00:00', 'deleted_at' => now(),
        ]);
        config(['services.apisperu.token' => 'token-prueba']);
        Http::fake(['dniruc.apisperu.com/*' => Http::response([
            'success' => true, 'nombres' => 'Maria Elena',
            'apellidoPaterno' => 'Quispe', 'apellidoMaterno' => 'Rojas',
        ])]);

        $this->getJson('/api/docentes/consultar-dni?dni=77100148')
            ->assertOk()->assertJsonPath('registrado', false)
            ->assertJsonPath('datos.nombres', 'Maria Elena');

        $this->postJson('/api/docentes', [
            'dni' => '77100148', 'nombres' => 'Maria Elena',
            'apellido_paterno' => 'Quispe', 'apellido_materno' => 'Rojas',
            'genero' => 'FEMENINO', 'grado' => 'Dra.',
            'categoria' => 'CONTRATADO', 'escuela_id' => 1,
            'email' => 'maria@example.com', 'activo' => true,
        ])->assertCreated()->assertJsonPath('id', 1)
            ->assertJsonPath('nombres', 'Maria Elena')
            ->assertJsonPath('activo', true);

        $this->assertDatabaseCount('docentes', 1);
        $this->assertDatabaseHas('docentes', [
            'id' => 1, 'dni' => '77100148', 'deleted_at' => null,
            'nombres' => 'Maria Elena', 'categoria' => 'CONTRATADO',
        ]);
        $this->getJson('/api/docentes')->assertOk()->assertJsonPath('total', 1);
    }

    public function test_no_elimina_un_docente_con_expedientes_incluso_si_estan_retirados(): void
    {
        $datos = [
            'dni' => '98712345',
            'nombres' => 'Maria',
            'apellido_paterno' => 'Quispe',
            'genero' => 'FEMENINO',
            'grado' => 'Dra.',
            'categoria' => 'ORDINARIO_AUXILIAR',
            'escuela_id' => 1,
            'email' => 'maria@example.com',
            'activo' => true,
        ];

        $this->postJson('/api/docentes', $datos)->assertCreated()->assertJsonPath('id', 1);
        $this->getJson('/api/docentes/1')->assertOk()->assertJsonPath('dni', '98712345');
        $this->getJson('/api/docentes?busqueda=Quispe')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.id', 1);
        $this->putJson('/api/docentes/1', [...$datos, 'nombres' => 'Maria Elena'])
            ->assertOk()->assertJsonPath('nombres', 'Maria Elena');

        DB::statement('PRAGMA foreign_keys = ON');
        DB::table('expedientes')->insert(['id' => 1, 'docente_id' => 1]);

        $this->getJson('/api/docentes')->assertOk()->assertJsonPath('data.0.tiene_expedientes', true);
        $this->deleteJson('/api/docentes/1')->assertStatus(409)
            ->assertJsonPath('message', 'El docente tiene expedientes registrados. Desactívalo desde Modificar docente.');
        $this->assertDatabaseHas('docentes', ['id' => 1, 'dni' => '98712345', 'deleted_at' => null]);
        $this->assertDatabaseHas('docentes_historicos', ['id' => 1, 'nombres' => 'Maria Elena']);
        $this->getJson('/api/docentes/1')->assertOk();
        $this->getJson('/api/docentes')->assertOk()->assertJsonPath('total', 1);
        $this->assertDatabaseHas('expedientes', ['id' => 1, 'docente_id' => 1]);
        $this->assertSame('Maria Elena', Expediente::find(1)->docente->nombres);

        DB::table('expedientes')->where('id', 1)->update(['deleted_at' => now()]);
        $this->deleteJson('/api/docentes/1')->assertStatus(409);
        $this->assertDatabaseHas('docentes', ['id' => 1, 'deleted_at' => null]);
        $this->assertDatabaseHas('expedientes', ['id' => 1, 'docente_id' => 1]);
        $this->assertSame('Maria Elena', Expediente::withTrashed()->find(1)->docente->nombres);
    }

    public function test_elimina_de_la_base_de_datos_un_docente_sin_expedientes(): void
    {
        DB::table('docentes')->insert([
            'id' => 1, 'dni' => '98712345', 'nombres' => 'Maria', 'apellido_paterno' => 'Quispe',
            'escuela_id' => 1, 'activo' => 1,
        ]);

        $this->deleteJson('/api/docentes/1')->assertNoContent();
        $this->assertDatabaseCount('docentes', 0);
        $this->assertDatabaseCount('docentes_historicos', 0);
        $this->getJson('/api/docentes')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_no_elimina_un_docente_registrado_de_nuevo_si_conserva_expedientes_historicos(): void
    {
        DB::table('docentes')->insert([
            'id' => 2, 'dni' => '98712345', 'nombres' => 'Maria', 'apellido_paterno' => 'Quispe',
            'escuela_id' => 1, 'activo' => 1,
        ]);
        DB::table('docentes_historicos')->insert([
            'id' => 1, 'dni' => '98712345', 'nombres' => 'Maria', 'apellido_paterno' => 'Quispe',
            'deleted_at' => now(),
        ]);
        DB::table('expedientes')->insert(['id' => 1, 'docente_id' => 1]);

        $this->getJson('/api/docentes')->assertOk()->assertJsonPath('data.0.tiene_expedientes', true);
        $this->deleteJson('/api/docentes/2')->assertStatus(409);
        $this->assertDatabaseHas('docentes', ['id' => 2, 'dni' => '98712345']);
        $this->assertDatabaseHas('expedientes', ['id' => 1, 'docente_id' => 1]);
    }

    public function test_cambio_de_estado_solo_actualiza_activo_y_exige_autorizacion(): void
    {
        DB::table('docentes')->insert([
            'id' => 1, 'dni' => '98712345', 'nombres' => 'Maria', 'apellido_paterno' => 'Quispe',
            'grado' => 'Dra.', 'tipo_contrato' => 'CONTRATADO', 'categoria' => 'CONTRATADO',
            'escuela_id' => 1, 'activo' => 1,
        ]);

        $this->patchJson('/api/docentes/1/estado', [])->assertUnprocessable()->assertJsonValidationErrors('activo');
        $this->patchJson('/api/docentes/1/estado', ['activo' => 'incorrecto'])
            ->assertUnprocessable()->assertJsonValidationErrors('activo');
        $this->patchJson('/api/docentes/1/estado', ['activo' => false, 'nombres' => 'Alterado'])
            ->assertOk()->assertJsonPath('activo', false)->assertJsonPath('tipo_contrato', 'CONTRATADO');
        $this->assertDatabaseHas('docentes', ['id' => 1, 'nombres' => 'Maria', 'categoria' => 'CONTRATADO', 'activo' => 0]);

        $usuario = new Usuario;
        $usuario->forceFill(['id' => 2]);
        $usuario->setRelation('rolRef', new Rol(['nombre' => 'Secretaria']));
        $this->actingAs($usuario);
        $this->getJson('/api/docentes/1')->assertOk();
        $this->patchJson('/api/docentes/1/estado', ['activo' => true])->assertForbidden();
        $this->putJson('/api/docentes/1', ['activo' => true])->assertForbidden();
        $this->deleteJson('/api/docentes/1')->assertForbidden();
    }

    public function test_secretaria_puede_consultar_dni_y_registrar_docente_sin_permiso_de_edicion_o_eliminacion(): void
    {
        $usuario = new Usuario;
        $usuario->forceFill(['id' => 2]);
        $usuario->setRelation('rolRef', new Rol(['nombre' => 'Secretaria']));
        $this->actingAs($usuario);

        config(['services.apisperu.token' => 'token-prueba']);
        Http::fake(['dniruc.apisperu.com/*' => Http::response([
            'success' => true, 'nombres' => 'Maria Elena',
            'apellidoPaterno' => 'Quispe', 'apellidoMaterno' => 'Rojas',
        ])]);

        $this->getJson('/api/docentes/consultar-dni?dni=77100148')
            ->assertOk()->assertJsonPath('datos.nombres', 'Maria Elena');
        $this->postJson('/api/docentes', [
            'dni' => '77100148', 'nombres' => 'Maria Elena',
            'apellido_paterno' => 'Quispe', 'apellido_materno' => 'Rojas',
            'genero' => 'FEMENINO', 'grado' => 'Dra.', 'categoria' => 'CONTRATADO',
            'escuela_id' => 1, 'email' => 'maria@example.com', 'activo' => true,
        ])->assertCreated()->assertJsonPath('dni', '77100148');

        $this->getJson('/api/docentes')->assertOk()->assertJsonPath('total', 1);
        $this->putJson('/api/docentes/1', ['nombres' => 'Cambio'])->assertForbidden();
        $this->deleteJson('/api/docentes/1')->assertForbidden();
    }

    public function test_calidad_no_puede_consultar_dni_ni_registrar_docentes(): void
    {
        $usuario = new Usuario;
        $usuario->forceFill(['id' => 3]);
        $usuario->setRelation('rolRef', new Rol(['nombre' => 'Calidad']));
        $this->actingAs($usuario);

        $this->getJson('/api/docentes/consultar-dni?dni=77100148')->assertForbidden();
        $this->postJson('/api/docentes', [])->assertForbidden();
    }
}
