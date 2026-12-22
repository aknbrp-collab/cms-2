<?php

use Database\Seeders\DownloadMenuSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Link the Download page in the Pondok menu of an existing install. Does
     * nothing on a fresh database without sites; the demo seeder does it there.
     */
    public function up(): void
    {
        (new DownloadMenuSeeder)->run();
    }

    /**
     * The menu is the admin's from here on.
     */
    public function down(): void {}
};
