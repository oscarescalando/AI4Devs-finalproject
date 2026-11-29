<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Registro de exportaciones (ISSUE-079/RF-67, TQ-049): RNF-16 exige que las
// exportaciones con PII queden auditadas — se registran TODAS (quién, cuándo,
// evento, filtros y columnas, nº de filas, IP). El CONTENIDO nunca se guarda:
// la fila es metadato sin PII. `kind` separa inscritos (TQ-049) de resultados
// (TQ-050) sobre la misma tabla. Reversible (G6): down elimina la tabla (los
// CHECK de MySQL caen con ella).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exports', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('event_id')->constrained('events')->restrictOnDelete();
            $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete();
            $table->string('kind', 20); // entries|results
            $table->string('format', 5); // csv|xlsx
            $table->json('columns'); // columnas exportadas (metadato, sin contenido)
            $table->json('filters'); // filtros vigentes al exportar
            $table->unsignedInteger('row_count');
            $table->string('ip', 45)->nullable();
            $table->timestamps();

            $table->index(['event_id', 'created_at']);
        });

        DB::statement("ALTER TABLE exports ADD CONSTRAINT exports_kind_check CHECK (kind IN ('entries', 'results'))");
        DB::statement("ALTER TABLE exports ADD CONSTRAINT exports_format_check CHECK (format IN ('csv', 'xlsx'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('exports');
    }
};
