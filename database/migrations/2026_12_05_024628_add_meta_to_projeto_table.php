<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projeto', function (Blueprint $table) {
            $table->text('meta')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('projeto', function (Blueprint $table) {
            $table->dropColumn('meta');
        });
    }
};
