<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            $table->foreignId('recipe_id')->nullable()->change();
            $table->string('custom_text')->nullable();
        });
    }

    public function down(): void
    {
        DB::table('menu_items')->whereNull('recipe_id')->delete();

        Schema::table('menu_items', function (Blueprint $table) {
            $table->dropColumn('custom_text');
            $table->foreignId('recipe_id')->nullable(false)->change();
        });
    }
};
