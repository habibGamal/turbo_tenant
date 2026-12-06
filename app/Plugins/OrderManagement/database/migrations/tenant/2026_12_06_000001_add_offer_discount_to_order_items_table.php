<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            // Money an offer took off this line; `total` is already net of it.
            $table->decimal('offer_discount', 10, 2)->default(0)->after('total');
            $table->string('offer_label')->nullable()->after('offer_discount');
        });
    }
};
