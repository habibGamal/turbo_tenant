<?php

declare(strict_types=1);

namespace App\Plugins\CatalogProducts\src\Enums;

/**
 * How a storefront section picks its products: by hand, or automatically from store data.
 */
enum SectionType: string
{
    case Manual = 'manual';
    case BestSellers = 'best_sellers';
    case Discounted = 'discounted';
    case Newest = 'newest';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }

    public function label(): string
    {
        return match ($this) {
            self::Manual => 'منتجات مختارة يدويًا',
            self::BestSellers => 'الأكثر مبيعًا',
            self::Discounted => 'خصومات',
            self::Newest => 'وصل حديثًا',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Manual => 'تختار المنتجات بنفسك أو تضيف منتجات فئة كاملة.',
            self::BestSellers => 'تُختار المنتجات تلقائيًا حسب الكمية المبيعة في آخر 90 يومًا، أو منذ البداية إن لم توجد مبيعات حديثة. يختفي القسم من الموقع إذا لم توجد مبيعات بعد.',
            self::Discounted => 'تُختار تلقائيًا المنتجات التي لها سعر بعد الخصم أو عرض سارٍ الآن، والأكبر خصمًا أولًا. يختفي القسم من الموقع إذا لم توجد خصومات.',
            self::Newest => 'تُعرض تلقائيًا أحدث المنتجات المضافة إلى المتجر.',
        };
    }

    public function isAutomatic(): bool
    {
        return $this !== self::Manual;
    }
}
