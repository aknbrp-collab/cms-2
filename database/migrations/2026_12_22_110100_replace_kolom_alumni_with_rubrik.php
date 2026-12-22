<?php

use Database\Seeders\RubrikSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Move the Pondok "Kolom Alumni" posts into Rubrik and update the menu
     * on an existing install. Does nothing on a fresh database without sites.
     */
    public function up(): void
    {
        (new RubrikSeeder)->run();
    }

    /**
     * The posts stay in Rubrik.
     */
    public function down(): void {}
};
