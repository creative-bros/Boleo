<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('units', function (Blueprint $table): void {
            $table->string('resident_type')->default('condomino');
        });
        Schema::table('resident_receipts', fn (Blueprint $table) => $table->boolean('fee_adjusted')->default(false));
        Schema::create('unit_monthly_fees', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('unit_id')->constrained()->cascadeOnDelete();
            $table->date('effective_from');
            $table->decimal('amount', 12, 2);
            $table->timestamps();
            $table->unique(['unit_id', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unit_monthly_fees');
        Schema::table('resident_receipts', fn (Blueprint $table) => $table->dropColumn('fee_adjusted'));
        Schema::table('units', fn (Blueprint $table) => $table->dropColumn('resident_type'));
    }
};
