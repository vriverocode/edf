<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sanciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rule_id')->nullable()->constrained('rules')->nullOnDelete();
            $table->foreignId('departament_id')->constrained('departaments')->cascadeOnDelete();
            $table->longText('description');
            $table->date('incident_date');
            $table->unsignedTinyInteger('status')->default(1);
            $table->date('resolved_date')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sanciones');
    }
};
