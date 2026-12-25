<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipping_discount_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_enabled')->default(false);
            $table->decimal('percentage', 5, 2)->default(0);
            $table->timestamps();
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->unsignedBigInteger('original_shipping_cost')->nullable()->after('shipping');
            $table->unsignedBigInteger('shipping_subsidy')->default(0)->after('original_shipping_cost');
            $table->decimal('shipping_discount_percentage', 5, 2)->default(0)->after('shipping_subsidy');
        });

        Schema::table('transaction_fulfillments', function (Blueprint $table) {
            $table->unsignedBigInteger('original_shipping_cost')->nullable()->after('shipping_cost');
            $table->unsignedBigInteger('shipping_subsidy')->default(0)->after('original_shipping_cost');
        });

        Schema::table('transaction_shipments', function (Blueprint $table) {
            $table->unsignedBigInteger('original_shipping_cost')->nullable()->after('shipping_cost');
            $table->unsignedBigInteger('shipping_subsidy')->default(0)->after('original_shipping_cost');
        });
    }

    public function down(): void
    {
        Schema::table('transaction_shipments', function (Blueprint $table) {
            $table->dropColumn(['original_shipping_cost', 'shipping_subsidy']);
        });

        Schema::table('transaction_fulfillments', function (Blueprint $table) {
            $table->dropColumn(['original_shipping_cost', 'shipping_subsidy']);
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn([
                'original_shipping_cost',
                'shipping_subsidy',
                'shipping_discount_percentage',
            ]);
        });

        Schema::dropIfExists('shipping_discount_settings');
    }
};
