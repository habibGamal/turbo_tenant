import { useState } from "react";
import { X } from "lucide-react";
import { useTranslation } from "react-i18next";
import type { SeasonId } from "@/types/seasonal";

function storageKey(season: SeasonId): string {
    return `seasonal-greeting-dismissed:${season}:${new Date().getFullYear()}`;
}

function wasDismissed(season: SeasonId): boolean {
    try {
        return window.localStorage.getItem(storageKey(season)) === "1";
    } catch {
        return false;
    }
}

/** A dismissible greeting strip above the header. Closing it hides it for this season. */
export function SeasonalGreetingBar({ season }: { season: SeasonId }) {
    const { t } = useTranslation();
    const [hidden, setHidden] = useState(() => wasDismissed(season));

    if (hidden) {
        return null;
    }

    const dismiss = () => {
        setHidden(true);
        try {
            window.localStorage.setItem(storageKey(season), "1");
        } catch {
            // Private mode: the bar simply comes back next visit.
        }
    };

    return (
        <div
            data-testid="seasonal-greeting"
            className="relative z-[41] bg-gradient-to-r from-red-700 via-red-600 to-emerald-700 text-white dark:from-red-900 dark:via-red-800 dark:to-emerald-900"
        >
            <div className="container mx-auto flex min-h-9 items-center justify-center gap-2 px-10 py-1.5 text-center text-sm font-medium">
                <span aria-hidden="true">🎄</span>
                <span>{t("seasonal.christmas.greeting")}</span>
                <span aria-hidden="true">✨</span>
            </div>
            <button
                type="button"
                onClick={dismiss}
                data-testid="seasonal-greeting-close"
                aria-label={t("seasonal.close")}
                className="absolute end-2 top-1/2 -translate-y-1/2 rounded-full p-1 text-white/80 transition hover:bg-white/15 hover:text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white/70"
            >
                <X className="h-4 w-4" />
            </button>
        </div>
    );
}
