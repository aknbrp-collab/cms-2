<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Rubrik articles (type "rubrik") are written by santri and alumni who
     * have no account: staff type the author's name, status and class.
     */
    public function up(): void
    {
        Schema::table('posts', function (Blueprint $table) {
            $table->string('author_name')->nullable()->after('author_id');
            $table->string('author_status', 16)->nullable()->after('author_name');
            $table->string('author_class', 50)->nullable()->after('author_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('posts', function (Blueprint $table) {
            $table->dropColumn(['author_name', 'author_status', 'author_class']);
        });
    }
};
