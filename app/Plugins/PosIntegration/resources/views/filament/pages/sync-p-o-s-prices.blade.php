<x-filament-panels::page>
    <div class="space-y-6">
        @php($gap = $this->priceGapCount())
        @if ($gap > 0)
            <div data-testid="price-gap-alert" role="alert" class="rounded-lg border border-warning-300 bg-warning-50 p-4 text-warning-800 dark:border-warning-700 dark:bg-warning-950 dark:text-warning-200">
                <strong>فرق سعر بين الموقع ونقطة البيع</strong>
                <span>— {{ $gap }} {{ $gap === 1 ? 'منتج' : 'منتجات' }}. تُحدَّث الأسعار تلقائياً عند تغييرها في نقطة البيع الرئيسية، ويمكنك مزامنتها من هنا.</span>
            </div>
        @endif
        {{ $this->table }}
    </div>
</x-filament-panels::page>
