<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Services\POS;

use App\Plugins\CatalogProducts\src\Models\ExtraOptionItem;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\OrderManagement\src\Models\OrderItem;
use App\Plugins\PosIntegration\src\Enums\PosLinkType;
use App\Plugins\PosIntegration\src\Enums\PosNoteLabel;
use App\Plugins\PosIntegration\src\Services\POS\Contracts\POSProductResolverInterface;
use App\Plugins\PosIntegration\src\Services\PosLinkRepository;
use Illuminate\Support\Facades\Log;

final class POSProductResolver implements POSProductResolverInterface
{
    /**
     * Links preloaded for one order: ['branch' => ?int, 'refs' => type => [id => posRef]].
     *
     * @var array{branch: int|null, refs: array<string, array<int, string>>}|null
     */
    private ?array $preloaded = null;

    /**
     * @var array<int, string>
     */
    private array $extraMappingTypes = [];

    public function __construct(private readonly PosLinkRepository $links) {}

    /**
     * Return a new resolver with the links of a whole order loaded in a fixed number of queries.
     */
    public function withLinksForOrder(Order $order): static
    {
        $items = $order->relationLoaded('items')
            ? $order->items
            : $order->items()->with(['extras', 'components'])->get();

        $clone = clone $this;
        $clone->preloaded = $clone->loadRefsForItems($items, $order->branch_id);

        return $clone;
    }

    /**
     * Check if an order item is fully mapped to POS.
     */
    public function isItemMapped(OrderItem $item, ?int $branchId = null): bool
    {
        return $this->resolveOrderItem($item, $branchId) !== null;
    }

    /**
     * Resolve POS item structure for an order item according to posRefObj specifications.
     *
     * @return array{
     *     quantity: float|int,
     *     notes: string,
     *     posRefObj: array<int, array{productRef: string, quantity: float|int}>
     * }|null
     */
    public function resolveOrderItem(OrderItem $item, ?int $branchId): ?array
    {
        if (! $item->isProductLine()) {
            return $this->resolveCompositeOrderItem($item, $branchId);
        }

        $notesData = [];

        if (! empty($item->notes)) {
            $notesData[PosNoteLabel::NOTES->value] = $item->notes;
        }

        $weightLabel = (! empty($item->weight_label))
            ? $item->weight_label
            : ($item->weightOptionValue?->label ?? ($item->weightOptionValue ? (string) $item->weightOptionValue->value : null));

        if (($item->weight_option_value_id || ! empty($item->weight_label)) && $item->weight_multiplier && $weightLabel) {
            $notesData[PosNoteLabel::WEIGHT->value] = '('.$item->weight_multiplier.' x) '.$weightLabel;
        }

        $refs = $this->refsFor($item, $branchId);

        // Mapped add-ons go to the POS as their own lines (see resolveExtraLines);
        // only the rest are described in the item notes.
        $noteExtras = $item->extras->reject(fn ($extra) => $this->mappedExtraRef($extra, $refs) !== null);
        if ($noteExtras->isNotEmpty()) {
            $notesData[PosNoteLabel::EXTRAS->value] = $noteExtras
                ->map(fn ($extra) => $this->extraName($extra).' (x'.$this->formatQuantity((float) $extra->quantity).')')
                ->join(', ');
        }

        // The variant's own link wins, then the product's link (a variant without a link
        // is sent as its product).
        $mainProductRef = $this->productOrVariantRef(
            $item->product_id ? (int) $item->product_id : null,
            $item->variant_id ? (int) $item->variant_id : null,
            $refs
        );

        // The chosen variant always goes in the notes, even when the variant has
        // its own POS link: that link often points at the same POS product
        // as the base item, so without the note the cashier can't tell which
        // variant the customer picked.
        if (($variantName = $this->variantName($item)) !== null) {
            $notesData[PosNoteLabel::TYPE->value] = $variantName;
        }

        // If neither variant nor base product mapping exists, item cannot be mapped
        if (! $mainProductRef) {
            return null;
        }

        return [
            'quantity' => (float) $item->quantity,
            'notes' => $this->formatNotes($notesData, $item->notes),
            'posRefObj' => [
                [
                    'productRef' => $mainProductRef,
                    'quantity' => 1,
                ],
            ],
        ];
    }

    /**
     * POS lines for the mapped add-ons of a product line, one per add-on, so
     * the POS shows each add-on like the website does: its own line, its own
     * count (add-on quantity x item count, or x weight multiplier for items
     * sold by weight, matching CartPriceCalculator) and only a note naming the
     * item it belongs to («إضافة على: …»), never the item's own notes.
     *
     * @return list<array{quantity: float|int, notes: string, posRefObj: array<int, array{productRef: string, quantity: int}>}>
     */
    public function resolveExtraLines(OrderItem $item, ?int $branchId): array
    {
        if (! $item->isProductLine() || $item->extras->isEmpty()) {
            return [];
        }

        $refs = $this->refsFor($item, $branchId);
        $soldByWeight = $item->weight_option_value_id && $item->weight_multiplier;
        $itemCount = $soldByWeight ? (float) $item->weight_multiplier : (float) $item->quantity;

        $productName = $this->productName($item);
        $note = $productName !== null ? PosNoteLabel::ADDON_FOR->value.': '.$productName : '';

        $lines = [];
        foreach ($item->extras as $extra) {
            $ref = $this->mappedExtraRef($extra, $refs);
            if ($ref === null) {
                continue;
            }

            $quantity = (float) $extra->quantity * $itemCount;
            $lines[] = [
                'quantity' => fmod($quantity, 1.0) === 0.0 ? (int) $quantity : $quantity,
                'notes' => $note,
                'posRefObj' => [
                    [
                        'productRef' => $ref,
                        'quantity' => 1,
                    ],
                ],
            ];
        }

        return $lines;
    }

    /**
     * POS refs (type => id => ref) that apply to the given items for a branch.
     *
     * @param  iterable<OrderItem>  $items
     * @return array{branch: int|null, refs: array<string, array<int, string>>}
     */
    private function loadRefsForItems(iterable $items, ?int $branchId): array
    {
        /** @var array<string, array<int, int>> $ids */
        $ids = [];

        foreach ($items as $item) {
            if (! $item->isProductLine()) {
                if (! empty($item->line_reference_id)) {
                    $ids[(string) $item->line_type][] = (int) $item->line_reference_id;
                }
            }

            if ($item->product_id) {
                $ids[PosLinkType::Product->value][] = (int) $item->product_id;
            }
            if ($item->variant_id) {
                $ids[PosLinkType::Variant->value][] = (int) $item->variant_id;
            }

            foreach ($item->extras as $extra) {
                if ($extra->extra_option_item_id) {
                    $ids[PosLinkType::ExtraItem->value][] = (int) $extra->extra_option_item_id;
                }
            }

            $components = $item->relationLoaded('components')
                ? $item->components
                : (method_exists($item, 'components') ? $item->components()->get() : []);

            foreach ($components as $component) {
                if ($component->product_id) {
                    $ids[PosLinkType::Product->value][] = (int) $component->product_id;
                }
                if ($component->variant_id) {
                    $ids[PosLinkType::Variant->value][] = (int) $component->variant_id;
                }
                if (! empty($component->extras) && is_array($component->extras)) {
                    foreach ($component->extras as $extra) {
                        $extraId = $extra['extra_option_item_id'] ?? $extra['id'] ?? null;
                        if ($extraId) {
                            $ids[PosLinkType::ExtraItem->value][] = (int) $extraId;
                        }
                    }
                }
            }
        }

        $extraIds = array_values(array_unique($ids[PosLinkType::ExtraItem->value] ?? []));
        if ($extraIds !== []) {
            $types = ExtraOptionItem::query()
                ->whereIn('id', $extraIds)
                ->pluck('pos_mapping_type', 'id')
                ->toArray();

            foreach ($types as $id => $type) {
                $this->extraMappingTypes[(int) $id] = $type ?: 'pos_item';
            }
        }

        $refs = [];
        foreach ($ids as $type => $typeIds) {
            $refs[$type] = $this->links->refsForBranch($type, $typeIds, $branchId);
        }

        return ['branch' => $branchId, 'refs' => $refs];
    }

    /**
     * Refs for an item: the order preload when it matches the branch, else loaded for this item alone.
     *
     * @return array<string, array<int, string>>
     */
    private function refsFor(OrderItem $item, ?int $branchId): array
    {
        if ($this->preloaded !== null && $this->preloaded['branch'] === $branchId) {
            return $this->preloaded['refs'];
        }

        return $this->loadRefsForItems([$item], $branchId)['refs'];
    }

    /**
     * The POS ref an add-on is sent as, or null when it stays in the notes
     * (pos_mapping_type 'notes', no extra option item, or no mapping).
     */
    /**
     * @param  array<string, array<int, string>>  $refs
     */
    private function mappedExtraRef(mixed $extra, array $refs): ?string
    {
        if (! $extra->extra_option_item_id) {
            return null;
        }

        $mappingType = $extra->relationLoaded('extraOptionItem') && $extra->extraOptionItem !== null
            ? $extra->extraOptionItem->pos_mapping_type
            : $this->getExtraMappingType((int) $extra->extra_option_item_id);

        if ($mappingType === 'notes') {
            return null;
        }

        return $refs[PosLinkType::ExtraItem->value][(int) $extra->extra_option_item_id] ?? null;
    }

    /**
     * Arabic name first (the POS UI is Arabic), then the snapshot name, then the catalog.
     */
    private function extraName(mixed $extra): string
    {
        foreach ([$extra->extra_name_ar ?? null, $extra->extraOptionItem?->name_ar, $extra->extra_name ?? null, $extra->extraOptionItem?->name] as $name) {
            if (filled($name)) {
                return (string) $name;
            }
        }

        return PosNoteLabel::EXTRA_DEFAULT->value;
    }

    private function productName(OrderItem $item): ?string
    {
        foreach ([$item->product_name_ar, $item->product?->name_ar, $item->product_name, $item->product?->name] as $name) {
            if (filled($name)) {
                return (string) $name;
            }
        }

        return null;
    }

    private function variantName(OrderItem $item): ?string
    {
        foreach ([$item->variant_name_ar, $item->variant?->name_ar, $item->variant_name, $item->variant?->name] as $name) {
            if (filled($name)) {
                return (string) $name;
            }
        }

        return null;
    }

    private function formatQuantity(float $quantity): string
    {
        return fmod($quantity, 1.0) === 0.0 ? (string) (int) $quantity : (string) $quantity;
    }

    /**
     * Resolve POS item structure for a composite order item (package/combo).
     *
     * @return array{
     *     quantity: float|int,
     *     notes: string,
     *     posRefObj: array<int, array{productRef: string, quantity: float|int}>
     * }|null
     */
    private function resolveCompositeOrderItem(OrderItem $item, ?int $branchId): ?array
    {
        $refs = $this->refsFor($item, $branchId);
        $packageRef = $refs[(string) $item->line_type][(int) $item->line_reference_id] ?? null;

        $components = $item->relationLoaded('components')
            ? $item->components
            : $item->components()->get();

        // 1. Package-level mapping: send ONE posRefObj for the combo, components with extras and notes in notes
        if ($packageRef !== null) {
            $posRefObj = [
                [
                    'productRef' => $packageRef,
                    'quantity' => 1,
                ],
            ];

            $notesData = [];

            if (! empty($item->notes)) {
                $notesData[PosNoteLabel::NOTES->value] = $item->notes;
            }

            $componentNotesList = $components->map(function ($c) {
                $group = ! empty($c->group_name) ? $c->group_name : $c->group_name_ar;
                $product = ! empty($c->product_name) ? $c->product_name : $c->product_name_ar;
                $variant = ! empty($c->variant_name) ? $c->variant_name : $c->variant_name_ar;
                $variantStr = filled($variant) ? " ({$variant})" : '';
                $qty = (float) $c->quantity;
                $qtyStr = fmod($qty, 1.0) === 0.0 ? (string) (int) $qty : (string) $qty;
                $groupStr = filled($group) ? "{$group}: " : '';

                $cStr = "{$groupStr}{$product}{$variantStr} x{$qtyStr}";

                if (! empty($c->extras) && is_array($c->extras)) {
                    $extraParts = [];
                    foreach ($c->extras as $extra) {
                        $extraName = ! empty($extra['name']) ? $extra['name'] : ($extra['name_ar'] ?? PosNoteLabel::EXTRA_DEFAULT->value);
                        $extraQty = $extra['quantity'] ?? 1;
                        $extraParts[] = "{$extraName} (x{$extraQty})";
                    }
                    if (! empty($extraParts)) {
                        $cStr .= ' + '.implode(', ', $extraParts);
                    }
                }

                if (filled($c->notes)) {
                    $cStr .= " [{$c->notes}]";
                }

                return $cStr;
            })->join(', ');

            if (! empty($componentNotesList)) {
                $notesData[PosNoteLabel::COMPONENTS->value] = $componentNotesList;
            }

            return [
                'quantity' => (float) $item->quantity,
                'notes' => $this->formatNotes($notesData, $item->notes),
                'posRefObj' => $posRefObj,
            ];
        }

        // 2. Otherwise explode: each component -> posRefObj, component extras -> posRefObj or notes
        if ($components->isEmpty()) {
            return null;
        }

        $posRefObj = [];
        $extraNotesByComponent = [];

        foreach ($components as $component) {
            $productRef = $this->productOrVariantRef($component->product_id ? (int) $component->product_id : null, $component->variant_id ? (int) $component->variant_id : null, $refs);

            if (! $productRef) {
                Log::warning("POS mapping missing for composite line component: {$component->product_name} (product ID {$component->product_id})");

                return null;
            }

            $qty = (float) $component->quantity;
            $posRefObj[] = [
                'productRef' => $productRef,
                'quantity' => fmod($qty, 1.0) === 0.0 ? (int) $qty : $qty,
            ];

            $unmappedOrNotes = [];
            if (! empty($component->extras) && is_array($component->extras)) {
                foreach ($component->extras as $extra) {
                    $extraOptionItemId = (int) ($extra['extra_option_item_id'] ?? $extra['id'] ?? 0);
                    if (! $extraOptionItemId) {
                        continue;
                    }

                    $mappingType = $this->getExtraMappingType($extraOptionItemId);
                    $extraRef = $mappingType === 'pos_item'
                        ? ($refs[PosLinkType::ExtraItem->value][$extraOptionItemId] ?? null)
                        : null;

                    if ($extraRef !== null) {
                        $extraQty = (float) ($extra['quantity'] ?? 1);
                        $posRefObj[] = [
                            'productRef' => $extraRef,
                            'quantity' => fmod($extraQty, 1.0) === 0.0 ? (int) $extraQty : $extraQty,
                        ];
                    } else {
                        $unmappedOrNotes[] = $extra;
                    }
                }
            }
            $extraNotesByComponent[$component->id ?? spl_object_id($component)] = $unmappedOrNotes;
        }

        $notesData = [];

        if (! empty($item->notes)) {
            $notesData[PosNoteLabel::NOTES->value] = $item->notes;
        }

        $componentNotesList = $components->map(function ($c) use ($extraNotesByComponent) {
            $group = ! empty($c->group_name) ? $c->group_name : $c->group_name_ar;
            $product = ! empty($c->product_name) ? $c->product_name : $c->product_name_ar;
            $variant = ! empty($c->variant_name) ? $c->variant_name : $c->variant_name_ar;
            $variantStr = filled($variant) ? " ({$variant})" : '';
            $qty = (float) $c->quantity;
            $qtyStr = fmod($qty, 1.0) === 0.0 ? (string) (int) $qty : (string) $qty;
            $groupStr = filled($group) ? "{$group}: " : '';

            $cStr = "{$groupStr}{$product}{$variantStr} x{$qtyStr}";

            $unmappedOrNotes = $extraNotesByComponent[$c->id ?? spl_object_id($c)] ?? [];
            if (! empty($unmappedOrNotes)) {
                $extraParts = [];
                foreach ($unmappedOrNotes as $extra) {
                    $extraName = ! empty($extra['name']) ? $extra['name'] : ($extra['name_ar'] ?? PosNoteLabel::EXTRA_DEFAULT->value);
                    $extraQty = $extra['quantity'] ?? 1;
                    $extraParts[] = "{$extraName} (x{$extraQty})";
                }
                $cStr .= ' + '.implode(', ', $extraParts);
            }

            if (filled($c->notes)) {
                $cStr .= " [{$c->notes}]";
            }

            return $cStr;
        })->join(', ');

        if (! empty($componentNotesList)) {
            $notesData[PosNoteLabel::COMPONENTS->value] = $componentNotesList;
        }

        return [
            'quantity' => (float) $item->quantity,
            'notes' => $this->formatNotes($notesData, $item->notes),
            'posRefObj' => $posRefObj,
        ];
    }

    private function getExtraMappingType(int $extraOptionItemId): string
    {
        if (isset($this->extraMappingTypes[$extraOptionItemId])) {
            return $this->extraMappingTypes[$extraOptionItemId];
        }

        $type = ExtraOptionItem::query()
            ->where('id', $extraOptionItemId)
            ->value('pos_mapping_type');

        return $this->extraMappingTypes[$extraOptionItemId] = ($type ?: 'pos_item');
    }

    /**
     * The variant's own link, else the product's link.
     *
     * @param  array<string, array<int, string>>  $refs
     */
    private function productOrVariantRef(?int $productId, ?int $variantId, array $refs): ?string
    {
        if ($variantId !== null && isset($refs[PosLinkType::Variant->value][$variantId])) {
            return $refs[PosLinkType::Variant->value][$variantId];
        }

        return $productId !== null ? ($refs[PosLinkType::Product->value][$productId] ?? null) : null;
    }

    /**
     * Format notes data into expected POS format.
     *
     * @param  array<string, mixed>  $notesData
     */
    private function formatNotes(array $notesData, ?string $originalNotes): string
    {
        if (empty($notesData)) {
            return $originalNotes ?? '';
        }

        // If only original user note exists without extras/variants/weights, keep as clean string
        if (count($notesData) === 1 && isset($notesData[PosNoteLabel::NOTES->value])) {
            return (string) $notesData[PosNoteLabel::NOTES->value];
        }

        return 'json::'.json_encode($notesData, JSON_UNESCAPED_UNICODE);
    }
}
