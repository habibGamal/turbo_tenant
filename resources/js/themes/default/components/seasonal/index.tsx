import { useEffect } from "react";
import { ChristmasGarland } from "./ChristmasGarland";
import { SantaHat } from "./SantaHat";
import { SeasonalGreetingBar } from "./SeasonalGreetingBar";
import { Snowfall } from "./Snowfall";
import { usePrefersReducedMotion, useSeasonalTheme } from "./useSeasonalTheme";

export { useSeasonalTheme } from "./useSeasonalTheme";

/** Greeting bar shown above the header while a season is on. */
export function SeasonalTopBar() {
    const seasonal = useSeasonalTheme();
    if (!seasonal?.greeting) return null;
    return <SeasonalGreetingBar season={seasonal.season} />;
}

/** Lights hanging from the header. Render inside the (positioned) header. */
export function SeasonalHeaderDecor() {
    const seasonal = useSeasonalTheme();
    if (seasonal?.season !== "christmas") return null;
    return <ChristmasGarland />;
}

/** Hat on the store logo. Render inside a relatively positioned logo wrapper. */
export function SeasonalLogoDecor() {
    const seasonal = useSeasonalTheme();
    if (seasonal?.season !== "christmas") return null;
    return <SantaHat className="-top-3 -start-3 rtl:-scale-x-100" />;
}

/** Page-wide effects (snow) and the data-season flag on <html> for CSS hooks. */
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

    if (!seasonal?.snow || reducedMotion) return null;
    return <Snowfall />;
}
