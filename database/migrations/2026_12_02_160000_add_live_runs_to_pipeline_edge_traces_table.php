<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Connection traces are also kept for live runs (#263). is_live tells a
 * run's traces from a test's, so the canvas never mixes them and each kind
 * keeps its own newest few. outcomes holds the delivered, queued, skipped and
 * failed counts on a connection into a destination.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pipeline_edge_traces', function (Blueprint $table) {
            $table->boolean('is_live')->default(false)->after('project_run_id');
            $table->json('outcomes')->nullable()->after('items_out');
            $table->index(['project_id', 'is_live', 'project_run_id']);
        });
    }

    public function down(): void
    {
        Schema::table('pipeline_edge_traces', function (Blueprint $table) {
            $table->dropIndex(['project_id', 'is_live', 'project_run_id']);
            $table->dropColumn(['is_live', 'outcomes']);
        });
    }
};
