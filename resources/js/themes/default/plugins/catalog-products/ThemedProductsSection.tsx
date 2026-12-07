import React, { useState } from 'react';
import { Link } from 'react-router-dom';
import { useCatalogSections } from '@/plugins/catalog-products/api/useCatalogSections';
import { useCatalogCategories } from '@/plugins/catalog-products/api/useCatalogCategories';
import { Section, ProductSummary, Category } from '@/plugins/catalog-products/types';
import { Button } from '@/components/ui/button';
import { Star, TrendingUp, Flame, ArrowRight } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { toast } from 'sonner';
import ProductCard from './components/ProductCard';
import CategoriesSection from './components/CategoriesSection';
import { ImageWithFallback } from '@/components/ui/image';
import { CatalogSectionsSkeleton } from '@/components/ui/page-skeletons';
import { useAddToCart } from '@/plugins/cart-engine/api';
import { minOrderQuantity } from '@/lib/offers';

function pushUnavailableToEnd(products: ProductSummary[]): ProductSummary[] {
  const available: ProductSummary[] = [];
  const unavailable: ProductSummary[] = [];
  for (const product of products) {
    const isAvail = (product.is_active ?? true) && (product as any).is_available !== false;
    if (isAvail) {
      available.push(product);
    } else {
      unavailable.push(product);
    }
  }
  return [...available, ...unavailable];
}

function sectionIconFor(section: Section): string {
  switch (section.type) {
    case 'best_sellers':
      return 'trending';
    case 'discounted':
      return 'flame';
    default:
      return 'star';
  }
}

export interface ThemedProductsSectionProps {
  sections?: Section[];
}

export default function ThemedProductsSection({ sections: propSections }: ThemedProductsSectionProps) {
  const { t, i18n } = useTranslation();
  const { data: sections, isLoading } = useCatalogSections();
  const { data: categoriesData, isLoading: categoriesLoading } = useCatalogCategories();
  const { mutate: addToCartMutation } = useAddToCart();
  const [selectedCategory, setSelectedCategory] = useState<number | null>(null);
  const [addingToCart, setAddingToCart] = useState<Record<number, boolean>>({});

  // The server already drops empty sections; filter again so an empty one never renders.
  const sectionsToUse: Section[] = (propSections || sections || []).filter((s) => s.products.length > 0);
  const categories: Category[] = categoriesData || [];

  const displayedSections = selectedCategory
    ? sectionsToUse
        .map((s) => ({
          ...s,
          products: s.products.filter((p) => p.category?.id === selectedCategory),
        }))
        .filter((s) => s.products.length > 0)
    : sectionsToUse;

  const handleAddToCart = (e: React.MouseEvent, productId: number) => {
    e.preventDefault();
    e.stopPropagation();

    setAddingToCart((prev) => ({ ...prev, [productId]: true }));

    addToCartMutation(
      {
        product_id: productId,
        quantity: String(minOrderQuantity(sectionsToUse.flatMap((s) => s.products).find((p) => p.id === productId))),
      },
      {
        onSettled: () => {
          setAddingToCart((prev) => ({ ...prev, [productId]: false }));
        },
        onError: () => {
          toast.error(t('failedToAddToCart', 'Failed to add to cart'));
        },
      }
    );
  };

  const getSectionIcon = (iconName?: string) => {
    const iconClass = 'h-5 w-5';
    switch (iconName) {
      case 'trending':
        return <TrendingUp className={iconClass} />;
      case 'flame':
        return <Flame className={iconClass} />;
      case 'star':
      default:
        return <Star className={iconClass} />;
    }
  };

  if ((isLoading && sectionsToUse.length === 0) || categoriesLoading) {
    return <CatalogSectionsSkeleton />;
  }

  if (sectionsToUse.length === 0) {
    return null;
  }

  return (
    <>
      {/* Categories Section (Master Branch Grid) */}
      {categories.length > 0 && (
        <CategoriesSection categories={categories} />
      )}

      {displayedSections.map((section, sectionIndex) => (
        <section
          key={section.id}
          data-testid="catalog-section"
          className={`py-12 md:py-20 bg-background ${
            sectionIndex > 0 ? 'border-t border-border/50' : ''
          }`}
        >
          <div className="container mx-auto px-4">
            {/* Section Header */}
            <div className="flex flex-row items-end justify-between mb-10 md:mb-14 gap-4">
              <div className="space-y-3">
                <div className="flex items-center gap-2">
                  <div className="p-2 rounded-lg bg-primary/10">
                    <div className="text-primary">{getSectionIcon(sectionIconFor(section))}</div>
                  </div>
                  <h2 data-testid="section-title" className="text-3xl md:text-4xl font-bold tracking-tight">
                    {i18n.language === 'ar' && section.title_ar
                      ? section.title_ar
                      : section.title}
                  </h2>
                </div>
              </div>
              <Button asChild variant="outline" className="shadow-none">
                <Link to="/menu" data-testid="section-view-all" className="gap-1.5">
                  {t('viewAll')}
                  <ArrowRight className="h-4 w-4 rtl:rotate-180" />
                </Link>
              </Button>
            </div>

            {/* Products Grid */}
            <div className="grid sm:grid-cols-2 lg:grid-cols-4 gap-6">
              {pushUnavailableToEnd(section.products).map((product: ProductSummary, productIndex: number) => (
                <ProductCard
                  key={product.id}
                  product={product as any}
                  onAddToCart={handleAddToCart}
                  addingToCart={addingToCart[product.id]}
                  showFavorite={true}
                  priority={sectionIndex === 0 && productIndex < 2}
                />
              ))}
            </div>
          </div>
        </section>
      ))}
    </>
  );
}
