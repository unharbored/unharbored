<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Where a server Unharbored did not create is hosted ('Vultr'), typed by the user. Only a label: nothing is called with it. */
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table) {
            $table->string('hosted_at', 60)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table) {
            $table->dropColumn('hosted_at');
        });
    }
};
