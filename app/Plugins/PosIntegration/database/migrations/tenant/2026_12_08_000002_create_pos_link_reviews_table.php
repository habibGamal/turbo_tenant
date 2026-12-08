<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pos_link_reviews')) {
            return;
        }

        Schema::create('pos_link_reviews', function (Blueprint $table): void {
            $table->id();
            $table->string('reason', 64);
            $table->string('linkable_type', 32)->nullable();
            $table->unsignedBigInteger('linkable_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('pos_item_id');
            $table->string('old_table', 64);
            $table->unsignedBigInteger('old_row_id');
            $table->json('details')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index('resolved_at', 'idx_pos_link_reviews_resolved');
            $table->unique(['old_table', 'old_row_id', 'reason'], 'unique_pos_link_review_source');
        });
    }
};
