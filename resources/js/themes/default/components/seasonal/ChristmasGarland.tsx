const BULB_COLORS = ["#ef4444", "#facc15", "#22c55e", "#3b82f6", "#f97316"];
const BULBS = 28;

/** A string of twinkling lights that hangs from the bottom edge of the header. */
export function ChristmasGarland() {
    return (
        <div
            aria-hidden="true"
            data-testid="seasonal-garland"
            className="pointer-events-none absolute inset-x-0 top-full h-5 overflow-hidden"
        >
            <svg
                className="absolute inset-x-0 top-0 h-3 w-full text-emerald-800/70 dark:text-emerald-400/50"
                viewBox="0 0 100 6"
                preserveAspectRatio="none"
            >
                <path
                    d={Array.from({ length: BULBS }, (_, i) => {
                        const step = 100 / BULBS;
                        return `${i === 0 ? "M0,0 " : ""}Q${(i + 0.5) * step},5 ${(i + 1) * step},0`;
                    }).join(" ")}
                    fill="none"
                    stroke="currentColor"
                    strokeWidth="0.35"
                    vectorEffect="non-scaling-stroke"
                />
            </svg>
            <div className="absolute inset-x-0 top-0 flex justify-around">
                {Array.from({ length: BULBS }, (_, i) => (
                    <span
                        key={i}
                        className="seasonal-bulb mt-[6px] block h-2.5 w-1.5 rounded-b-full rounded-t-sm"
                        style={{
                            backgroundColor: BULB_COLORS[i % BULB_COLORS.length],
                            color: BULB_COLORS[i % BULB_COLORS.length],
                            animationDelay: `${(i % 5) * 0.35}s`,
                        }}
                    />
                ))}
            </div>
        </div>
    );
}
