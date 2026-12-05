<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projeto', function (Blueprint $table) {
            $table->unsignedInteger('matricula_gestor')->nullable();

            $table->foreign('matricula_gestor')
                ->references('matricula_funcionario')
                ->on('funcionario')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('projeto', function (Blueprint $table) {
            $table->dropForeign(['matricula_gestor']);
            $table->dropColumn('matricula_gestor');
        });
    }
};
