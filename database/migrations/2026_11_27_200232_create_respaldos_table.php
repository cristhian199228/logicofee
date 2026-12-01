<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('respaldos', function (Blueprint $table) {
            $table->id();
            $table->string('tipo', 20);
            $table->string('archivo');
            $table->unsignedBigInteger('bytes')->nullable();
            $table->string('destino')->nullable();
            $table->boolean('exitoso');
            $table->text('detalle')->nullable();
            $table->timestamp('verificado_en')->nullable();
            $table->timestamps();

            $table->index(['tipo', 'exitoso', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('respaldos');
    }
};
