<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Tabel => kolom sesudah mana video_url ditambahkan.
     *
     * Dicek dengan hasColumn() karena di server production kolom ini mungkin
     * sudah ditambahkan manual sebelum migration ini pernah dijalankan.
     */
    private array $tables = [
        'programs' => 'thumbnail',
        'announcements' => 'content',
        'kajian_schedules' => 'description',
    ];

    public function up(): void
    {
        foreach ($this->tables as $table => $after) {
            if (Schema::hasColumn($table, 'video_url')) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($after) {
                $blueprint->string('video_url')->nullable()->after($after);
            });
        }
    }

    public function down(): void
    {
        foreach (array_keys($this->tables) as $table) {
            if (! Schema::hasColumn($table, 'video_url')) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropColumn('video_url');
            });
        }
    }
};
