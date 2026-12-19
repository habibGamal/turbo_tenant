import { useEffect, useRef } from "react";

interface Flake {
    x: number;
    y: number;
    r: number;
    speed: number;
    drift: number;
    phase: number;
    alpha: number;
}

/**
 * Light falling snow drawn on one fixed canvas. It never takes clicks,
 * pauses while the tab is hidden and keeps the flake count low on phones.
 */
export function Snowfall() {
    const canvasRef = useRef<HTMLCanvasElement>(null);

    useEffect(() => {
        const canvas = canvasRef.current;
        const ctx = canvas?.getContext("2d");
        if (!canvas || !ctx) return;

        let width = 0;
        let height = 0;
        let flakes: Flake[] = [];
        let frame = 0;
        let last = performance.now();

        const makeFlake = (anywhere: boolean): Flake => ({
            x: Math.random() * width,
            y: anywhere ? Math.random() * height : -10,
            r: 1.2 + Math.random() * 2.6,
            speed: 18 + Math.random() * 38,
            drift: 8 + Math.random() * 18,
            phase: Math.random() * Math.PI * 2,
            alpha: 0.55 + Math.random() * 0.4,
        });

        const resize = () => {
            const dpr = Math.min(window.devicePixelRatio || 1, 2);
            width = window.innerWidth;
            height = window.innerHeight;
            canvas.width = Math.round(width * dpr);
            canvas.height = Math.round(height * dpr);
            canvas.style.width = `${width}px`;
            canvas.style.height = `${height}px`;
            ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
            const count = width < 768 ? 35 : 70;
            flakes = Array.from({ length: count }, () => makeFlake(true));
        };

        const tick = (now: number) => {
            const dt = Math.min((now - last) / 1000, 0.05);
            last = now;
            ctx.clearRect(0, 0, width, height);
            // White flakes vanish on a light page, so tint them icy blue there.
            const dark = document.documentElement.classList.contains("dark");
            const rgb = dark ? "255, 255, 255" : "147, 180, 214";
            ctx.shadowColor = dark ? "rgba(148, 163, 184, 0.6)" : "rgba(71, 105, 145, 0.35)";
            ctx.shadowBlur = 2;
            for (const flake of flakes) {
                flake.phase += dt;
                flake.y += flake.speed * dt;
                flake.x += Math.sin(flake.phase) * flake.drift * dt;
                if (flake.y > height + 10) {
                    Object.assign(flake, makeFlake(false));
                }
                ctx.beginPath();
                ctx.arc(flake.x, flake.y, flake.r, 0, Math.PI * 2);
                ctx.fillStyle = `rgba(${rgb}, ${flake.alpha})`;
                ctx.fill();
            }
            frame = requestAnimationFrame(tick);
        };

        const onVisibility = () => {
            cancelAnimationFrame(frame);
            if (!document.hidden) {
                last = performance.now();
                frame = requestAnimationFrame(tick);
            }
        };

        resize();
        frame = requestAnimationFrame(tick);
        window.addEventListener("resize", resize);
        document.addEventListener("visibilitychange", onVisibility);

        return () => {
            cancelAnimationFrame(frame);
            window.removeEventListener("resize", resize);
            document.removeEventListener("visibilitychange", onVisibility);
        };
    }, []);

    return (
        <canvas
            ref={canvasRef}
            aria-hidden="true"
            data-testid="seasonal-snow"
            className="pointer-events-none fixed inset-0 z-[35]"
        />
    );
}
