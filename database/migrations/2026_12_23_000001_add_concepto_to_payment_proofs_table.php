<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_proofs', function (Blueprint $table): void {
            $table->string('concepto')->nullable()->after('unit_id');
        });
    }

    public function down(): void
    {
        Schema::table('payment_proofs', function (Blueprint $table): void {
            $table->dropColumn('concepto');
        });
    }
};
