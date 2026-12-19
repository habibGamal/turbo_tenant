import { useEffect } from "react";
import { Snowfall } from "./Snowfall";
import { usePrefersReducedMotion, useSeasonalTheme } from "./useSeasonalTheme";

export { useSeasonalTheme } from "./useSeasonalTheme";

/** Page-wide seasonal effects (Christmas: snow) and the data-season flag on <html> for CSS hooks. */
export function SeasonalEffects() {
    const seasonal = useSeasonalTheme();
    const reducedMotion = usePrefersReducedMotion();

    useEffect(() => {
        const root = document.documentElement;
        if (seasonal) {
            root.dataset.season = seasonal.season;
        } else {
            delete root.dataset.season;
        }
        return () => {
            delete root.dataset.season;
        };
    }, [seasonal?.season]);

    if (!seasonal || reducedMotion) return null;
    return <Snowfall />;
}
