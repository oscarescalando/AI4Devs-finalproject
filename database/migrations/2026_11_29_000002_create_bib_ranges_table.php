<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Bloques de dorsales por carrera (RF-29, ISSUE-063 heredada, TQ-055): la
// distancia vive en la carrera (TQ-025), así que el rango [bib_from, bib_to]
// es UNO por carrera (UNIQUE race_id). La asignación sigue siendo "siguiente
// libre" — ahora dentro del bloque, saltando las ocupadas DEL EVENTO (la
// unicidad es del evento, INV-03). Reversible (G6): down elimina la tabla.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bib_ranges', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('race_id')->unique()->constrained('races')->restrictOnDelete();
            $table->unsignedInteger('bib_from');
            $table->unsignedInteger('bib_to');
            $table->timestamps();
        });

        DB::statement('ALTER TABLE bib_ranges ADD CONSTRAINT bib_ranges_from_to_check CHECK (bib_from <= bib_to)');
    }

    public function down(): void
    {
        Schema::dropIfExists('bib_ranges');
    }
};
