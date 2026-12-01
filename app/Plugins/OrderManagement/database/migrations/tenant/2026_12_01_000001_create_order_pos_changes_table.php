<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('order_pos_changes')) {
            return;
        }

        Schema::create('order_pos_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            // 'return' (a POS return) or 'update' (the cashier changed lines or totals after accept).
            $table->string('kind', 20);
            // The POS's own id for this change, so a resent update is applied once.
            $table->string('pos_change_id', 100);
            // Returns: the refunded amount. Updates: the new order total.
            $table->decimal('amount', 10, 2)->default(0);
            $table->json('payload');
            $table->timestamps();

            $table->unique(['order_id', 'kind', 'pos_change_id'], 'uq_order_pos_changes_change');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_pos_changes');
    }
};
