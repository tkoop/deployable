<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up() {
        if (!Schema::hasColumn('sites', 'run_user')) {
            Schema::table('sites', function (Blueprint $table) {
                $table->string('run_user')->nullable();
            });
        }

        if (!Schema::hasColumn('sites', 'start_command')) {
            Schema::table('sites', function (Blueprint $table) {
                $table->text('start_command')->nullable();
            });
        }
    }

    public function down() {
        // handled by the original migration
    }
};
