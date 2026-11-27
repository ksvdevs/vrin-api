<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expediente_articulos', function (Blueprint $table) {
            $table->json('bases_indexadoras')->nullable()->after('base_indexadora');
        });
    }

    public function down(): void
    {
        Schema::table('expediente_articulos', function (Blueprint $table) {
            $table->dropColumn('bases_indexadoras');
        });
    }
};
