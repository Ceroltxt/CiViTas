<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('funcionario_avatars', function (Blueprint $table) {
            $table->unsignedInteger('matricula_funcionario')->primary();
            $table->string('mime_type', 50);
            $table->text('image_data');
            $table->timestamps();

            $table->foreign('matricula_funcionario')
                ->references('matricula_funcionario')
                ->on('funcionario')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('funcionario_avatars');
    }
};
