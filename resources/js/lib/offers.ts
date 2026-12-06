export interface ProductOffer {
    id: number;
    label: string;
    discount_type: 'percent' | 'fixed';
    discount_value: number;
    min_quantity: number;
    ends_at: string | null;
}

/** Money one offer takes off a single unit priced at `unitPrice`. */
export function offerDiscountPerUnit(offer: ProductOffer, unitPrice: number): number {
    const raw =
        offer.discount_type === 'percent'
            ? (unitPrice * Math.min(100, Number(offer.discount_value))) / 100
            : Number(offer.discount_value);

    return Math.max(0, Math.min(raw, unitPrice));
}

/**
 * The offer a line gets: offers never stack, so the one taking the most money off wins.
 * Mirrors the server (ProductOfferResolver); the server stays the source of truth.
 *
 * @param orderedQuantity units ordered (packs for weighed products)
 * @param finalQuantity units priced (weight x multiplier for weighed products)
 */
export function bestOffer(
    offers: ProductOffer[] | undefined,
    orderedQuantity: number,
    unitPrice: number,
    finalQuantity: number = orderedQuantity,
): { offer: ProductOffer; discount: number } | null {
    let best: { offer: ProductOffer; discount: number } | null = null;

    for (const offer of offers ?? []) {
        if (offer.ends_at && new Date(offer.ends_at).getTime() <= Date.now()) continue;
        if (orderedQuantity < Math.max(1, offer.min_quantity)) continue;

        const discount = Math.round(offerDiscountPerUnit(offer, unitPrice) * finalQuantity * 100) / 100;
        if (discount > 0 && (!best || discount > best.discount)) {
            best = { offer, discount };
        }
    }

    return best;
}

/** Smallest quantity a customer may order of a product (1 when there is no minimum). */
export function minOrderQuantity(product?: { min_order_quantity?: number | null; sell_by_weight?: boolean } | null): number {
    if (!product || product.sell_by_weight) return 1;
    return Math.max(1, Number(product.min_order_quantity ?? 1));
}
