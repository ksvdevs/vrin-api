<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('validaciones_calidad', function (Blueprint $table) {
            $table->string('editorial_revista')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('validaciones_calidad', function (Blueprint $table) {
            $table->dropColumn('editorial_revista');
        });
    }
};
