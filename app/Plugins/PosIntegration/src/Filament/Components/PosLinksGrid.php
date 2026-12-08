<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Filament\Components;

use App\Plugins\LocationsDelivery\src\Models\Branch;
use App\Plugins\PosIntegration\src\Enums\PosLinkType;
use App\Plugins\PosIntegration\src\Services\PosCatalogOptions;
use App\Plugins\PosIntegration\src\Services\PosLinkRepository;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Text;
use Illuminate\Database\Eloquent\Model;

/**
 * «الربط مع نقطة البيع»: a fixed grid with one row for «كل الفروع» and one row per active
 * branch, each with a searchable POS item select. An empty select means no link for that row.
 *
 * Not a Repeater and not a relationship: it loads from and saves through PosLinkRepository,
 * on the record the surrounding schema is bound to (page, relation manager modal or
 * repeater item), once the record exists.
 *
 * State (not dehydrated) is keyed `all` and `branch_{id}`.
 */
final class PosLinksGrid extends Group
{
    public const string STATE_PATH = 'pos_links';

    private const string ALL = 'all';

    private ?PosLinkType $linkType = null;

    private ?string $note = null;

    public static function forType(PosLinkType $type): static
    {
        $static = self::make();
        $static->linkType = $type;

        $static
            ->statePath(self::STATE_PATH)
            ->dehydrated(false)
            ->columnSpanFull()
            ->schema(fn (PosLinksGrid $component): array => $component->rows())
            ->afterStateHydrated(function (PosLinksGrid $component, ?Model $record): void {
                $component->state($component->loadState($record));
            })
            ->saveRelationshipsUsing(function (PosLinksGrid $component, ?Model $record): void {
                $component->persist($record);
            });

        return $static;
    }

    /**
     * @return array<string, string> ref => label, for the «كل الفروع» row or a branch
     */
    public static function optionsFor(?Branch $branch): array
    {
        $catalog = app(PosCatalogOptions::class);

        return ($branch instanceof Branch ? $catalog->forBranch($branch) : $catalog->forSource())['options'];
    }

    /**
     * A short note shown above the grid.
     */
    public function note(?string $note): static
    {
        $this->note = $note;

        return $this;
    }

    /**
     * @return array<string, string|null> state key => POS item ref
     */
    public function loadState(?Model $record): array
    {
        $state = [self::ALL => null];
        foreach ($this->branches() as $branch) {
            $state[self::branchKey($branch)] = null;
        }

        if ($record === null || ! $record->exists || $this->linkType === null) {
            return $state;
        }

        foreach (app(PosLinkRepository::class)->forTarget($this->linkType, (int) $record->getKey()) as $link) {
            $key = $link->branch_id === null ? self::ALL : 'branch_'.$link->branch_id;

            // Links of inactive branches are not shown and are left as they are.
            if (array_key_exists($key, $state)) {
                $state[$key] = $link->pos_item_id;
            }
        }

        return $state;
    }

    public function persist(?Model $record): void
    {
        if ($record === null || ! $record->exists || $this->linkType === null) {
            return;
        }

        $state = $this->getRawState();
        $state = is_array($state) ? $state : [];
        $repository = app(PosLinkRepository::class);
        $id = (int) $record->getKey();

        $repository->set($this->linkType, $id, null, self::cleanRef($state[self::ALL] ?? null));

        foreach ($this->branches() as $branch) {
            $repository->set($this->linkType, $id, (int) $branch->getKey(), self::cleanRef($state[self::branchKey($branch)] ?? null));
        }
    }

    /**
     * @return list<Text|Select>
     */
    public function rows(): array
    {
        $rows = [];

        if ($this->note !== null) {
            $rows[] = Text::make($this->note)->columnSpanFull();
        }

        $rows[] = $this->rowSelect(self::ALL, 'كل الفروع', null);

        foreach ($this->branches() as $branch) {
            $rows[] = $this->rowSelect(self::branchKey($branch), (string) $branch->name, $branch);
        }

        return $rows;
    }

    private static function branchKey(Branch $branch): string
    {
        return 'branch_'.$branch->getKey();
    }

    private static function cleanRef(mixed $value): ?string
    {
        return is_scalar($value) && mb_trim((string) $value) !== '' ? mb_trim((string) $value) : null;
    }

    private function rowSelect(string $name, string $label, ?Branch $branch): Select
    {
        $catalog = app(PosCatalogOptions::class);
        $reachable = fn (): bool => ($branch instanceof Branch ? $catalog->forBranch($branch) : $catalog->forSource())['reachable'];
        $options = fn (): array => self::optionsFor($branch);

        return Select::make($name)
            ->label($label)
            ->placeholder('بدون ربط')
            ->searchable()
            ->native(false)
            ->options(function (mixed $state) use ($options): array {
                $available = $options();

                // The saved ref stays selectable even when the POS no longer lists it.
                if (is_string($state) && $state !== '' && ! array_key_exists($state, $available)) {
                    $available[$state] = $state;
                }

                return $available;
            })
            ->getSearchResultsUsing(function (string $search) use ($options, $reachable): array {
                $needle = mb_strtolower(mb_trim($search));
                $results = array_filter(
                    $options(),
                    fn (string $label, string|int $ref): bool => $needle === '' || str_contains(mb_strtolower($label), $needle) || str_contains(mb_strtolower((string) $ref), $needle),
                    ARRAY_FILTER_USE_BOTH,
                );

                // Unreachable POS (or an item it does not list): let the admin type the ref by hand.
                if (mb_trim($search) !== '' && ($results === [] || ! $reachable())) {
                    $results[mb_trim($search)] = 'استخدام الرقم: '.mb_trim($search);
                }

                return array_slice($results, 0, 50, true);
            })
            ->getOptionLabelUsing(fn (mixed $value): ?string => $value === null || $value === '' ? null : ($options()[(string) $value] ?? (string) $value))
            ->hint(fn (): ?string => $reachable() ? null : ($branch instanceof Branch ? 'تعذر الاتصال بنقطة بيع هذا الفرع؛ يمكنك كتابة الرقم يدوياً' : 'تعذر الاتصال بنقطة بيع فرع مصدر المنتجات؛ يمكنك كتابة الرقم يدوياً'))
            ->hintColor('warning')
            ->helperText($branch instanceof Branch ? 'اتركه فارغاً لاستخدام ربط كل الفروع' : null);
    }

    /**
     * @return \Illuminate\Support\Collection<int, Branch>
     */
    private function branches(): \Illuminate\Support\Collection
    {
        return Branch::query()->where('is_active', true)->orderBy('name')->get();
    }
}
