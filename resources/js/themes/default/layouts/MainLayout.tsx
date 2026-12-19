import React from 'react';
import Navigation from '@/themes/default/components/Navigation';
import Footer from '@/themes/default/components/Footer';
import FloatingWhatsAppButton from '@/themes/default/components/FloatingWhatsAppButton';
import { PageTransition } from '@/components/PageTransition';
import { cn } from '@/lib/utils';
import { SeasonalEffects, SeasonalTopBar } from '@/themes/default/components/seasonal';

interface MainLayoutProps {
    children: React.ReactNode;
    categories?: Array<{ id: number; name: string }>;
    cartItemsCount?: number;
    className?: string;
}

export default function MainLayout({ children, categories = [], cartItemsCount = 0, className }: MainLayoutProps) {
    return (
        <div className={cn("min-h-screen flex flex-col bg-background pb-[calc(4.5rem+env(safe-area-inset-bottom))] md:pb-0", className)}>
            {/* Seasonal greeting (only while the admin has a season on) */}
            <SeasonalTopBar />

            {/* Navigation */}
            <Navigation categories={categories} cartItemsCount={cartItemsCount} />

            {/* Main Content with Page Transition */}
            <div className="flex-1">
                <PageTransition>
                    {children}
                </PageTransition>
            </div>

            {/* Footer */}
            <Footer />

            {/* Floating WhatsApp CTA */}
            <FloatingWhatsAppButton />

            {/* Seasonal page effects such as snow */}
            <SeasonalEffects />
        </div>
    );
}
