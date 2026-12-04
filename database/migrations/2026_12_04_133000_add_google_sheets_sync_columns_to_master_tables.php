<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $products = DB::table('products')->select('id', 'catalogue')->get();
        foreach ($products as $p) {
            $clean = preg_replace('/\s+/u', ' ', trim(str_replace("\u{00A0}", ' ', (string) $p->catalogue)));
            if ($clean !== $p->catalogue) {
                DB::table('products')->where('id', $p->id)->update(['catalogue' => $clean]);
            }
        }

        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'principal_grouping')) {
                $table->string('principal_grouping', 150)->nullable()->after('principal_id');
            }
            if (!Schema::hasColumn('products', 'product_function')) {
                $table->string('product_function', 150)->nullable()->after('category');
            }
            if (!Schema::hasColumn('products', 'harga_pl')) {
                $table->decimal('harga_pl', 15, 2)->nullable()->after('unit');
            }
            $table->unique('catalogue', 'products_catalogue_unique');
        });

        Schema::table('customers', function (Blueprint $table) {
            if (!Schema::hasColumn('customers', 'npwp_name')) {
                $table->string('npwp_name', 255)->nullable()->after('name');
            }
            if (!Schema::hasColumn('customers', 'top')) {
                $table->string('top', 50)->nullable()->after('pic_group');
            }
            if (!Schema::hasColumn('customers', 'npwp')) {
                $table->string('npwp', 50)->nullable()->after('top');
            }
        });

        Schema::table('customer_pics', function (Blueprint $table) {
            if (!Schema::hasColumn('customer_pics', 'gender')) {
                $table->string('gender', 30)->nullable()->after('name');
            }
            if (!Schema::hasColumn('customer_pics', 'status')) {
                $table->string('status', 50)->nullable()->after('email');
            }
            if (!Schema::hasColumn('customer_pics', 'address')) {
                $table->text('address')->nullable()->after('status');
            }
            if (!Schema::hasColumn('customer_pics', 'delivery_cluster')) {
                $table->string('delivery_cluster', 100)->nullable()->after('address');
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique('products_catalogue_unique');
            $table->dropColumn(['principal_grouping', 'product_function', 'harga_pl']);
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['npwp_name', 'top', 'npwp']);
        });

        Schema::table('customer_pics', function (Blueprint $table) {
            $table->dropColumn(['gender', 'status', 'address', 'delivery_cluster']);
        });
    }
};
