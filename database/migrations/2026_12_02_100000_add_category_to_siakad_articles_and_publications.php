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
        // SIAKAD contract 1.3: articles written in SIAKAD (type "article") come
        // with a category (App\Enums\ArticleCategory), as received and as published.
        Schema::table('siakad_articles', function (Blueprint $table) {
            $table->string('category', 32)->nullable()->after('type');
        });

        Schema::table('publications', function (Blueprint $table) {
            $table->string('category', 32)->nullable()->after('type')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('publications', function (Blueprint $table) {
            $table->dropIndex(['category']);
            $table->dropColumn('category');
        });

        Schema::table('siakad_articles', function (Blueprint $table) {
            $table->dropColumn('category');
        });
    }
};
