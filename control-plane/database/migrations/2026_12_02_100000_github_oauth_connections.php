<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * GitHub works like Forge: one OAuth app for the instance and a team connects its own account. The per-team GitHub
 * Apps are gone. An application that cloned through one now clones with its deploy key, which the Source settings
 * can add to GitHub for it once the team is connected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('github_connections', function (Blueprint $table) {
            $table->id();
            $table->string('organization_id')->unique();
            $table->string('login');
            $table->unsignedBigInteger('connected_by')->nullable();
            $table->timestamps();
        });

        DB::table('sites')->where('git_source', 'github_app')->update(['git_source' => 'deploy_key']);
        Schema::dropIfExists('github_apps');
    }

    public function down(): void
    {
        Schema::dropIfExists('github_connections');
    }
};
