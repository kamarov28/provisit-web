<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'is_demo')) {
                $table->boolean('is_demo')->default(false)->after('is_active');
            }
            if (! Schema::hasColumn('products', 'demo_status')) {
                $table->string('demo_status', 50)->nullable()->after('is_demo');
            }

            $table->dropUnique('products_catalogue_unique');
            $table->unique(['catalogue', 'is_demo'], 'products_catalogue_demo_unique');
            $table->index(['principal_id', 'is_active', 'is_demo', 'catalogue'], 'products_principal_active_demo_cat_idx');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex('products_principal_active_demo_cat_idx');
            $table->dropUnique('products_catalogue_demo_unique');
            $table->unique('catalogue', 'products_catalogue_unique');
            $table->dropColumn(['is_demo', 'demo_status']);
        });
    }
};