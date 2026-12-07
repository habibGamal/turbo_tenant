<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // Smallest quantity of this product a customer may order; 1 means no minimum.
            $table->unsignedSmallInteger('min_order_quantity')->default(1)->after('sell_by_weight');
        });
    }
};
