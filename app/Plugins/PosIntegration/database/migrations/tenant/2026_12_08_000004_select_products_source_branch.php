<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Picks the products source branch for stores that only had the legacy repository link: when
 * `products_repo_link` equals the link of exactly one branch (trimmed, no trailing slash,
 * host compared without case), that branch becomes `products_source_branch_id`. Nothing is
 * changed when the setting is already set or when zero or several branches match.
 *
 * The legacy link and key stay as they are (they remain the fallback).
 */
return new class() extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('settings') || ! Schema::hasTable('branches')) {
            return;
        }

        $existing = DB::table('settings')->where('key', 'products_source_branch_id')->value('value');
        if ($existing !== null && mb_trim((string) $existing) !== '') {
            return;
        }

        $legacy = $this->normalize((string) DB::table('settings')->where('key', 'products_repo_link')->value('value'));
        if ($legacy === '') {
            return;
        }

        $matches = DB::table('branches')
            ->whereNotNull('link')
            ->get(['id', 'link'])
            ->filter(fn (object $branch): bool => $this->normalize((string) $branch->link) === $legacy)
            ->pluck('id');

        if ($matches->count() !== 1) {
            return;
        }

        $now = now();

        if (DB::table('settings')->where('key', 'products_source_branch_id')->exists()) {
            DB::table('settings')->where('key', 'products_source_branch_id')->update(['value' => (string) $matches->first(), 'updated_at' => $now]);

            return;
        }

        DB::table('settings')->insert([
            'key' => 'products_source_branch_id',
            'value' => (string) $matches->first(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Trimmed, no trailing slash, scheme and host in lower case (the path keeps its case).
     */
    private function normalize(string $url): string
    {
        $url = mb_rtrim(mb_trim($url), '/');
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['host'])) {
            return mb_strtolower($url);
        }

        return mb_strtolower((string) ($parts['scheme'] ?? 'http')).'://'
            .mb_strtolower((string) $parts['host'])
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .($parts['path'] ?? '')
            .(isset($parts['query']) ? '?'.$parts['query'] : '');
    }
};
