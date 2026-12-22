<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('access_approved_at')->nullable();
        });

        // Old public registrations cannot be distinguished from staff accounts.
        // Existing auxiliary accounts require explicit administrator approval.
        DB::table('users')->update(['remember_token' => null]);
        DB::table('users')->where('role', 'admin')->update(['access_approved_at' => now()]);
        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->delete();
        }
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('access_approved_at'));
    }
};
