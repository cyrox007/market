<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_territory_boundaries', function (Blueprint $table) {
            $table->id();
            $table->string('external_id', 128)->unique();
            $table->string('region_external_id', 128)->index();
            $table->string('label');
            $table->string('kind', 32);
            $table->json('hierarchy');
            $table->json('geometry');
            $table->string('source', 255);
            $table->date('source_date');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_territory_boundaries');
    }
};
