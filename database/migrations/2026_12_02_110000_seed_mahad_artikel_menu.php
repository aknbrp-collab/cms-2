<?php

use Database\Seeders\ArtikelMenuSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Point the Ma'had "Publikasi & Riset" menu at the new Artikel section
     * on an existing install (SIAKAD contract 1.3). Does nothing on a fresh
     * database without sites; the demo seeder builds the new menu there.
     */
    public function up(): void
    {
        (new ArtikelMenuSeeder)->run();
    }

    /**
     * The menu is the admin's from here on.
     */
    public function down(): void {}
};
