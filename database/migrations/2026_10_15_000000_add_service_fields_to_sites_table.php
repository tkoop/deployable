<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up() {
        Schema::table('sites', function (Blueprint $table) {
            $table->string('run_user')->nullable()->after('proxy_port');
            $table->text('start_command')->nullable()->after('run_user');
        });
    }

    public function down() {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['run_user', 'start_command']);
        });
    }
};
