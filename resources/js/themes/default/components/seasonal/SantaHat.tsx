import { cn } from "@/lib/utils";

/** A small Santa hat that sits on the corner of the store logo. */
export function SantaHat({ className }: { className?: string }) {
    return (
        <svg
            aria-hidden="true"
            data-testid="seasonal-logo-hat"
            viewBox="0 0 64 52"
            className={cn("pointer-events-none absolute z-10 h-6 w-7 drop-shadow-sm", className)}
        >
            <path d="M8 40 C14 18 30 4 50 8 C44 14 46 22 52 30 L56 40 Z" fill="#dc2626" />
            <path d="M50 8 C56 10 58 18 56 24" fill="none" stroke="#b91c1c" strokeWidth="3" strokeLinecap="round" />
            <circle cx="56" cy="26" r="6" fill="#ffffff" />
            <rect x="4" y="38" width="56" height="11" rx="5.5" fill="#ffffff" />
        </svg>
    );
}
