<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// ISSUE-165 (TQ-042, heredada ISSUE-052) — Check-in del día de carrera:
// marca temporal de confirmación por inscripción. Nullable (sin confirmar
// = NULL); la hora la pone el SERVIDOR en CheckInEntry, jamás el cliente.
//
// Índices: NINGUNO nuevo, a propósito. Los contadores del tablero filtran
// por oleada y entries.wave_id ya quedó indexado por el FK de InnoDB en la
// migración 000003; confirmar/desmarcar es una escritura puntual por PK.
// Un compuesto (wave_id, checked_in_at) no se justifica en la escala de
// esta fase — si el escaneo de conteo algún día pesa, se añade entonces.
// Reversible (G6): down elimina la columna.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entries', function (Blueprint $table) {
            $table->timestamp('checked_in_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('entries', function (Blueprint $table) {
            $table->dropColumn('checked_in_at');
        });
    }
};
