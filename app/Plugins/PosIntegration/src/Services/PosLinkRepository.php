<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Services;

use App\Plugins\PosIntegration\src\Enums\PosLinkType;
use App\Plugins\PosIntegration\src\Models\PosLink;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The only place that reads or writes `pos_links`.
 *
 * Resolution rule everywhere: the link for the order's branch wins, then the general link
 * (branch NULL). With no branch only general links count.
 */
final class PosLinkRepository
{
    /**
     * Links (branch and general) of the given targets that apply to a branch.
     *
     * @param  list<int>  $ids
     * @return Collection<int, PosLink>
     */
    public function forBranch(PosLinkType|string $type, array $ids, ?int $branchId): Collection
    {
        $ids = array_values(array_unique(array_filter(array_map(intval(...), $ids))));

        if ($ids === []) {
            return new Collection();
        }

        return $this->query($type)
            ->whereIn('linkable_id', $ids)
            ->where(fn (Builder $q) => $this->appliesToBranch($q, $branchId))
            ->get();
    }

    /**
     * POS item ref per target id for a branch (branch link, else general link).
     * Targets without a link are absent.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    public function refsForBranch(PosLinkType|string $type, array $ids, ?int $branchId): array
    {
        $refs = [];

        // General rows first so a branch row overwrites them.
        foreach ($this->forBranch($type, $ids, $branchId)->sortBy(fn (PosLink $l): int => $l->branch_id === null ? 0 : 1) as $link) {
            $refs[$link->linkable_id] = $link->pos_item_id;
        }

        return $refs;
    }

    public function resolveRef(PosLinkType|string $type, int $id, ?int $branchId): ?string
    {
        return $this->refsForBranch($type, [$id], $branchId)[$id] ?? null;
    }

    /**
     * Whether a target has a link that applies: with no branch (before one is chosen) any
     * link counts; with a branch, only a general link or that branch's link.
     */
    public function hasLink(PosLinkType|string $type, int $id, ?int $branchId = null): bool
    {
        return $this->query($type)
            ->where('linkable_id', $id)
            ->when($branchId !== null, fn (Builder $q) => $q->where(fn (Builder $q) => $this->appliesToBranch($q, $branchId)))
            ->exists();
    }

    /**
     * Whether any target of this type is linked at all.
     */
    public function hasAny(PosLinkType|string $type): bool
    {
        return $this->query($type)->exists();
    }

    /**
     * Which of the given targets have any link (any branch).
     *
     * @param  list<int>  $ids
     * @return array<int, bool>
     */
    public function linkedIds(PosLinkType|string $type, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->query($type)
            ->whereIn('linkable_id', $ids)
            ->distinct()
            ->pluck('linkable_id')
            ->mapWithKeys(fn ($id): array => [(int) $id => true])
            ->all();
    }

    /**
     * Ids of the targets of a type that carry a link to this POS item.
     *
     * @return list<int>
     */
    public function idsForRef(PosLinkType|string $type, string $posItemId): array
    {
        return $this->query($type)
            ->where('pos_item_id', $posItemId)
            ->distinct()
            ->pluck('linkable_id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Target id => POS item id for the given POS items (first link wins when several share a ref).
     *
     * @param  list<string>  $posItemIds
     * @return array<string, int>
     */
    public function targetsByRef(PosLinkType|string $type, array $posItemIds): array
    {
        if ($posItemIds === []) {
            return [];
        }

        $byRef = [];
        foreach ($this->query($type)->whereIn('pos_item_id', $posItemIds)->orderBy('id')->get() as $link) {
            $byRef[$link->pos_item_id] ??= $link->linkable_id;
        }

        return $byRef;
    }

    /**
     * Every POS item id that any link points at.
     *
     * @return list<string>
     */
    public function allRefs(): array
    {
        return PosLink::query()->distinct()->pluck('pos_item_id')->map(fn ($ref): string => (string) $ref)->values()->all();
    }

    /**
     * Every link of one target (all branches).
     *
     * @return Collection<int, PosLink>
     */
    public function forTarget(PosLinkType|string $type, int $id): Collection
    {
        return $this->query($type)->where('linkable_id', $id)->orderBy('id')->get();
    }

    /**
     * Create, change or (with an empty ref) remove the link of a target for a branch.
     */
    public function set(PosLinkType|string $type, int $id, ?int $branchId, ?string $posItemId): ?PosLink
    {
        $existing = $this->query($type)
            ->where('linkable_id', $id)
            ->when($branchId === null, fn (Builder $q) => $q->whereNull('branch_id'), fn (Builder $q) => $q->where('branch_id', $branchId))
            ->first();

        $posItemId = $posItemId !== null ? mb_trim($posItemId) : null;

        if ($posItemId === null || $posItemId === '') {
            $existing?->delete();

            return null;
        }

        if ($existing instanceof PosLink) {
            if ($existing->pos_item_id !== $posItemId) {
                $existing->update(['pos_item_id' => $posItemId]);
            }

            return $existing;
        }

        return PosLink::query()->create([
            'linkable_type' => $this->typeValue($type),
            'linkable_id' => $id,
            'branch_id' => $branchId,
            'pos_item_id' => $posItemId,
        ]);
    }

    /**
     * Replace all links of a target with the given branch => ref rows (null key = every branch).
     *
     * @param  list<array{branch_id: int|null, pos_item_id: string|null}>  $rows
     */
    public function replaceForTarget(PosLinkType|string $type, int $id, array $rows): void
    {
        $keep = [];
        foreach ($rows as $row) {
            $branchId = ! empty($row['branch_id']) ? (int) $row['branch_id'] : null;
            $this->set($type, $id, $branchId, $row['pos_item_id'] ?? null);
            $keep[] = $branchId ?? 0;
        }

        $this->forTarget($type, $id)
            ->reject(fn (PosLink $link): bool => in_array($link->branch_id ?? 0, $keep, true))
            ->each(fn (PosLink $link): ?bool => $link->delete());
    }

    /**
     * Remove every link of a target (its owner was deleted).
     */
    public function deleteForTarget(PosLinkType|string $type, int $id): int
    {
        return $this->query($type)->where('linkable_id', $id)->delete();
    }

    /**
     * Restrict a query on a catalog table to the rows that have NO link of this type
     * (any branch), matching the row id against $column.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function whereNotLinked(Builder $query, PosLinkType|string $type, string $column): Builder
    {
        $table = (new PosLink())->getTable();

        return $query->whereNotExists(fn ($q) => $q->selectRaw('1')
            ->from($table)
            ->where($table.'.linkable_type', $this->typeValue($type))
            ->whereColumn($table.'.linkable_id', $column));
    }

    /**
     * @return Builder<PosLink>
     */
    private function query(PosLinkType|string $type): Builder
    {
        return PosLink::query()->where('linkable_type', $this->typeValue($type));
    }

    /**
     * @param  Builder<PosLink>  $query
     */
    private function appliesToBranch(Builder $query, ?int $branchId): void
    {
        $query->whereNull('branch_id')->when($branchId !== null, fn (Builder $q) => $q->orWhere('branch_id', $branchId));
    }

    private function typeValue(PosLinkType|string $type): string
    {
        return $type instanceof PosLinkType ? $type->value : $type;
    }
}
