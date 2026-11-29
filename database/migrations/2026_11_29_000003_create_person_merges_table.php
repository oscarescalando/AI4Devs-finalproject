<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Auditoría de fusiones de personas (RF-24/ISSUE-059 heredada, TQ-056;
// RNF-16): quién fusionó, cuándo, en qué canónica y el SNAPSHOT de la
// duplicada (documento y nombre en texto — la evidencia del registro: la
// fila de la persona desaparece, el merged NO). Reversible (G6).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('person_merges', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('canonical_person_id')->constrained('persons')->restrictOnDelete();
            $table->string('duplicate_document', 30);
            $table->string('duplicate_name', 220);
            $table->foreignId('merged_by')->constrained('accounts')->restrictOnDelete();
            $table->timestamps();

            $table->index(['canonical_person_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('person_merges');
    }
};
