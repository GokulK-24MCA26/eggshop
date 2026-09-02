<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // FIX 14: add softDeletes + audit for compliance
        $tables = ['sales_invoices','purchase_invoices','expenses','customers','suppliers','trays','products','users'];
        foreach ($tables as $table) {
            if (Schema::hasTable($table) && !Schema::hasColumn($table, 'deleted_at')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->softDeletes();
                });
            }
        }
        // activity log table for audit
        if (!Schema::hasTable('activity_logs')) {
            Schema::create('activity_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->string('action'); // created, updated, deleted, restored
                $table->string('model_type');
                $table->unsignedBigInteger('model_id')->nullable();
                $table->json('changes')->nullable();
                $table->ipAddress('ip')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        $tables = ['sales_invoices','purchase_invoices','expenses','customers','suppliers','trays','products','users'];
        foreach ($tables as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'deleted_at')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropSoftDeletes();
                });
            }
        }
        Schema::dropIfExists('activity_logs');
    }
};
