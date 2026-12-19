import { useEffect, useState } from "react";
import { useTenantSafe } from "@/core/context/TenantContext";
import type { SeasonalThemeConfig } from "@/types/seasonal";

const KNOWN_SEASONS = ["christmas"];

/** The active seasonal theme from the store bootstrap, or null when the admin has it off. */
export function useSeasonalTheme(): SeasonalThemeConfig | null {
    const tenant = useTenantSafe();
    const value = tenant?.settings?.seasonal_theme as SeasonalThemeConfig | null | undefined;

    if (!value || !KNOWN_SEASONS.includes(value.season)) {
        return null;
    }

    return value;
}

/** True when the visitor asked the OS to reduce motion. */
export function usePrefersReducedMotion(): boolean {
    const query = "(prefers-reduced-motion: reduce)";
    const [reduced, setReduced] = useState(
        () => typeof window !== "undefined" && window.matchMedia?.(query).matches === true
    );

    useEffect(() => {
        const media = window.matchMedia?.(query);
        if (!media) return;
        const onChange = () => setReduced(media.matches);
        media.addEventListener("change", onChange);
        return () => media.removeEventListener("change", onChange);
    }, []);

    return reduced;
}
