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
        Schema::create('excel_configs', function (Blueprint $table) {
            $table->id();

            $table->foreignId('excel_import_id')
                ->constrained('excel_imports')
                ->cascadeOnDelete();

            $table->string('table_name');

            $table->integer('screen_sequence')->nullable();

            $table->string('unique_field_name');

            $table->string('mandatory')->nullable();

            $table->string('is_unique')->nullable();

            $table->string('core_or_addon')->nullable();

            $table->string('data_type')->nullable();

            $table->text('spec')->nullable();

            $table->string('on_screen')->nullable();

            $table->string('screen_name')->nullable();

            $table->text('default_value')->nullable();

            $table->timestamps();

            $table->index('unique_field_name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('excel_configs');
    }
};
