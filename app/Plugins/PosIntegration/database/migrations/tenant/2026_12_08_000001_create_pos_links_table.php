<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pos_links')) {
            return;
        }

        Schema::create('pos_links', function (Blueprint $table): void {
            $table->id();
            $table->string('linkable_type', 32);
            $table->unsignedBigInteger('linkable_id');
            $table->foreignId('branch_id')->nullable()->constrained('branches')->cascadeOnDelete();
            $table->string('pos_item_id');
            $table->timestamps();

            // Virtual (MySQL 8 rejects STORED generated columns over ON DELETE CASCADE foreign keys):
            // lets the unique index treat "all branches" (NULL) as one value.
            $table->unsignedBigInteger('branch_key')->virtualAs('COALESCE(branch_id, 0)');

            $table->unique(['linkable_type', 'linkable_id', 'branch_key'], 'unique_pos_link');
            $table->index(['linkable_type', 'linkable_id'], 'idx_pos_links_target');
            $table->index('pos_item_id', 'idx_pos_links_pos_item');
        });
    }
};
