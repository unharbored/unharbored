<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A static site can be made from pasted or uploaded files instead of a repository.
 * sites.repository and deploy_key_public were already made nullable for container applications.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->string('source')->default('git');
        });

        Schema::create('site_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained('sites')->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('label')->nullable();
            $table->unsignedBigInteger('size_bytes');
            $table->unsignedInteger('file_count');
            $table->string('sha256', 64);
            // bucket: in the team's own bucket. server: on the control plane until the first deploy, then on the server.
            $table->string('storage');
            $table->string('saved_by')->nullable();
            $table->string('release_id')->nullable();
            $table->timestamps();

            $table->unique(['site_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_versions');
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};
