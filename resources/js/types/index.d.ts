export interface User {
    id: number;
    name: string;
    email: string;
    email_verified_at?: string;
}

export interface GuestUser {
    id: number;
    name: string;
    email?: string;
    phone: string;
    phone_country_code: string;
    street?: string;
    building?: string;
    floor?: string;
    apartment?: string;
    city?: string;
    area_id?: number;
    area?: Area;
    created_at: string;
    updated_at: string;
    full_phone: string;
}

export interface Category {
    id: number;
    name: string;
    name_ar?: string;
    description?: string;
    image?: string;
    sort_order?: number;
}

export interface ProductVariant {
    id: number;
    product_id: number;
    name: string;
    name_ar?: string;
    price: number | null;
    is_available: boolean;
    sort_order: number;
}

export interface ExtraOptionItem {
    id: number;
    extra_option_id: number;
    name: string;
    name_ar?: string;
    price: number;
    is_default: boolean;
    sort_order: number;
    pos_mapping_type: 'pos_item' | 'notes';
    allow_quantity: boolean;
}

export interface ExtraOption {
    id: number;
    name: string;
    name_ar?: string;
    description?: string;
    is_active: boolean;
    min_selections: number;
    max_selections?: number;
    allow_multiple: boolean;
    items: ExtraOptionItem[];
}

export interface WeightOptionValue {
    id: number;
    weight_option_id: number;
    value: string; // decimal as string, e.g., "0.25", "0.5", "1.0"
    label?: string; // e.g., "Quarter kg", "Half kg", "1 kg"
    sort_order: number;
}

export interface WeightOption {
    id: number;
    name: string;
    unit: string; // e.g., "kg", "lb"
    values: WeightOptionValue[];
}

export interface Product {
    id: number;
    name: string;
    name_ar?: string;
    description: string;
    descriptionAr?: string;
    image?: string;
    price: number;
    base_price?: number;
    price_after_discount?: number;
    category_id?: number;
    is_active?: boolean;
    sell_by_weight?: boolean;
    min_order_quantity?: number;
    offers?: import('@/lib/offers').ProductOffer[];
    weight_option?: WeightOption;
    category?: Category;
    categoryAr?: string;
    variants?: ProductVariant[];
    extra_option?: ExtraOption;
    extraOption?: ExtraOption;
    rating?: number;
    reviews_count?: number;
    reviewsCount?: number;
    has_variants?: boolean;
    has_extras?: boolean;
    has_options?: boolean;
    extra_option_id?: number | null;
    badge?: string;
    badgeAr?: string;
    isNew?: boolean;
    isTrending?: boolean;
}

export interface Review {
    id: number;
    user_name: string;
    rating: number;
    comment: string;
    images?: string[];
    created_at: string;
    user?: {
        id: number;
        name: string;
    };
}

export interface CartItemExtra {
    id: number;
    name: string;
    name_ar?: string;
    price: number;
    quantity: number;
}

export interface CartItem {
    id: number | string;
    product_id: number;
    quantity: number;
    weight_multiplier: number;
    product: {
        id: number;
        name: string;
        name_ar?: string;
        image?: string;
        sell_by_weight?: boolean;
        weight_option?: WeightOption | null;
    };
    variant?: {
        id: number;
        name: string;
        name_ar?: string;
    } | null;
    weight_option_value?: {
        id: number;
        value: string;
        label?: string;
    } | null;
    extras: CartItemExtra[];
    price: number;
    extras_total: number;
    subtotal: number;
}

export interface Cart {
    items: CartItem[];
    total: number;
}

export interface Address {
    id: number;
    user_id: number;
    area_id: number;
    phone_number: string;
    street: string;
    building: string;
    floor: string;
    apartment: string;
    full_address?: string;
    notes?: string;
    is_default: boolean;
    created_at?: string;
    updated_at?: string;
    area?: {
        id: number;
        name: string;
        name_ar?: string;
        shipping_cost: number;
        governorate?: {
            id: number;
            name: string;
            name_ar?: string;
        };
    };
}

export interface Governorate {
    id: number;
    name: string;
    name_ar?: string;
    is_active: boolean;
    sort_order: number;
    areas?: Area[];
}

export interface Area {
    id: number;
    name: string;
    name_ar?: string;
    shipping_cost: number;
    governorate_id: number;
    branch_id?: number;
    is_active: boolean;
    sort_order: number;
    governorate?: Governorate;
}

export interface Branch {
    id: number;
    name: string;
    phone_number?: string;
    address?: string;
    link?: string;
    is_active: boolean;
}

export interface OrderItemExtra {
    id: number;
    order_item_id: number;
    extra_option_item_id: number;
    extra_name: string;
    extra_name_ar?: string;
    extra_price: number;
    quantity: number;
}

export interface OrderItemComponent {
    source_id: number | null;
    group_name: string | null;
    group_name_ar: string | null;
    product_id: number | null;
    variant_id: number | null;
    product_name: string;
    product_name_ar: string | null;
    variant_name: string | null;
    variant_name_ar: string | null;
    quantity: number | string;
    unit_price_adjustment: number | string;
    extras?: Array<{
        id: number;
        name: string;
        name_ar?: string | null;
        price: number;
        quantity: number;
    }>;
    notes?: string | null;
}

export interface OrderItem {
    id: number;
    order_id: number;
    product_id: number | null;
    /** 'package' lines are combos: product_id is null and `components` lists what was picked. */
    type?: 'product' | 'package';
    reference_id?: number | null;
    notes?: string | null;
    components?: OrderItemComponent[];
    variant_id?: number;
    weight_option_value_id?: number;
    weight_multiplier: number;
    product_name: string;
    product_name_ar?: string;
    variant_name?: string;
    variant_name_ar?: string;
    quantity: string;
    unit_price: number;
    total: number;
    extras: OrderItemExtra[];
    product?: {
        id: number;
        name: string;
        name_ar?: string;
        image?: string;
        sell_by_weight?: boolean;
        weight_option?: WeightOption;
    };
    weight_option_value?: {
        id: number;
        value: string;
        label?: string;
    };
}

export interface Order {
    id: number;
    order_number: string;
    user_id?: number;
    guest_user_id?: number;
    branch_id: number;
    address_id?: number;
    coupon_id?: number;
    status: string;
    payment_status: string;
    payment_method: string;
    type: string;
    sub_total: number;
    tax: number;
    service: number;
    delivery_fee: number;
    discount: number;
    total: number;
    note?: string | null;
    customer_name?: string | null;
    customer_phone?: string | null;
    customer_email?: string | null;
    delivery_address?: Record<string, any> | null;
    created_at: string;
    updated_at: string;
    user?: User;
    guest_user?: GuestUser;
    branch?: Branch;
    address?: Address;
    items: OrderItem[];
}

export interface ProductShowCard {
    title: string;
    description: string;
    icon: string;
}

export type PageProps<
    T extends Record<string, unknown> = Record<string, unknown>,
> = T & {
    auth: {
        user: User;
    };
    settings: {
        image_placeholder: string;
        product_show_cards: ProductShowCard[];
        cod_fee: number;
        online_payments_enabled: boolean;
        whatsapp_number?: string | null;
        free_shipping_threshold?: number;
        simplified_address_enabled?: boolean;
        min_order_amount?: number;
    };
};


export interface Filters {
    search?: string;
    category_ids?: number[];
    category?: string | string[];
    min_price?: number;
    max_price?: number;
    sort_by?: string;
    sort_order?: string;
}

export interface PaginatedProducts {
    data: Product[];
}

export interface MenuPageProps extends PageProps {
    products: PaginatedProducts;
    categories: Category[];
    filters: Filters;
    cartItemsCount?: number;
    searchSuggestions?: Product[];
}
