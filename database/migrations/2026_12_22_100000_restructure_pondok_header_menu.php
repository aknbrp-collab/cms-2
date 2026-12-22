<?php

use Database\Seeders\PondokPublikasiMenuSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Move "Program Pendidikan" under "Profil" and turn "Berita" into
     * "Publikasi" on an existing install. Does nothing on a fresh database
     * without sites; the demo seeder does it there.
     */
    public function up(): void
    {
        (new PondokPublikasiMenuSeeder)->run();
    }

    /**
     * The menu is the admin's from here on.
     */
    public function down(): void {}
};
