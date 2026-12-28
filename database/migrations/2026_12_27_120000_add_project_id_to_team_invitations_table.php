<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A nullable project turns an invitation into a project-scoped one: the invited user joins the
     * team, but their grants only open the one project. The cascade removes the invitation when the
     * project is deleted, which revokes every pending invitation of that project.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('team_invitations', 'project_id')) {
            Schema::table('team_invitations', function (Blueprint $table) {
                $table->foreignId('project_id')->nullable()->after('team_id')->constrained('projects')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::table('team_invitations', function (Blueprint $table) {
            $table->dropColumn('project_id');
        });
    }
};
