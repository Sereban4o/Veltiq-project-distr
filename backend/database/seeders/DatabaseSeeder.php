<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            IssueTypeSeeder::class,
            IssueStatusSeeder::class,
            PermissionSeeder::class,
            BoardSeeder::class,
            // User documentation: the «Руководства» space with one article per
            // product section (database/presets/guides).
            GuidesSpaceSeeder::class,
        ]);
    }
}
