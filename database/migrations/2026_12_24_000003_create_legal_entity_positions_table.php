<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legal_entity_positions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('legal_entity_id')
                ->constrained('legal_entities', indexName: 'legal_entity_positions_legal_entity_id_foreign')->restrictOnDelete();
            $table->foreignId('position_id')
                ->constrained('positions', indexName: 'legal_entity_positions_position_id_foreign')->restrictOnDelete();
            $table->boolean('is_active');
            $table->timestampsTz();

            // Juga untuk foreign key gabungan dari tabel lain, jadi harus index penuh, bukan parsial menurut is_active.
            $table->unique(['legal_entity_id', 'position_id'], 'legal_entity_positions_legal_entity_id_position_id_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legal_entity_positions');
    }
};
