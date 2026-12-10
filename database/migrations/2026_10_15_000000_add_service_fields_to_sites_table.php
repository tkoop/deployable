<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up() {
        if (!Schema::hasColumn('sites', 'run_user')) {
            Schema::table('sites', function (Blueprint $table) {
                $table->string('run_user')->nullable()->after('proxy_port');
            });
        }

        if (!Schema::hasColumn('sites', 'start_command')) {
            Schema::table('sites', function (Blueprint $table) {
                $table->text('start_command')->nullable()->after('run_user');
            });
        }
    }

    public function down() {
        $drop = [];
        if (Schema::hasColumn('sites', 'start_command')) {
            $drop[] = 'start_command';
        }
        if (Schema::hasColumn('sites', 'run_user')) {
            $drop[] = 'run_user';
        }

        if ($drop !== []) {
            Schema::table('sites', function (Blueprint $table) use ($drop) {
                $table->dropColumn($drop);
            });
        }
    }
};
