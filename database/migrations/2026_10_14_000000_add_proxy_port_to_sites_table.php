<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up() {
        Schema::table('sites', function (Blueprint $table) {
            $table->unsignedSmallInteger('proxy_port')->nullable()->after('php_version');
        });
    }

    public function down() {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('proxy_port');
        });
    }
};
