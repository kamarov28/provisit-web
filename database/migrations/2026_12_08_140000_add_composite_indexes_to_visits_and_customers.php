<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->index(['is_archived', 'primary_sales_user_id'], 'visits_archived_sales_user_index');
            $table->index(['is_archived', 'created_by'], 'visits_archived_creator_index');
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->index(['is_active', 'name'], 'customers_active_name_index');
            $table->index(['is_active', 'sales_initial'], 'customers_active_sales_initial_index');
        });
    }

    public function down(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->dropIndex('visits_archived_sales_user_index');
            $table->dropIndex('visits_archived_creator_index');
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex('customers_active_name_index');
            $table->dropIndex('customers_active_sales_initial_index');
        });
    }
};