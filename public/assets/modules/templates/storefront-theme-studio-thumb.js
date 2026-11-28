/**
 * @file public/assets/modules/templates/storefront-theme-studio-thumb.js
 * @description SVG theme thumbnail generator for Storefront Theme Studio (`#1080` `view_templates`).
 *   Renders clean miniature previews for sticky, editorial split, floating pill, bento mosaic,
 *   and WCAG 2.2 AAA high-contrast storefront themes.
 * @license For full copyright and license information, please see the LICENSE.md file.
 */
(function () {
    "use strict";

    const SVG_NS = "http://www.w3.org/2000/svg";

    function svgEl(tag, attrs) {
        const node = document.createElementNS(SVG_NS, tag);
        Object.entries(attrs).forEach(([k, v]) => node.setAttribute(k, String(v)));
        return node;
    }

    function resolveThumbPalette(isWcag, isDark) {
        if (isWcag) return ["#ffffff", "#ffffff", "#000000"];
        if (isDark) return ["#0d121d", "#172033", "#e2e8f0"];
        return ["#f7f9fc", "#ffffff", "#1e293b"];
    }

    function appendHeaderSvg(svg, hdr, surf, pri, acc, text, isWcag) {
        if (isWcag) {
            svg.append(
                svgEl("rect", { x: 0, y: 0, width: 320, height: 24, fill: surf, stroke: text, "stroke-width": 2 }),
                svgEl("rect", { x: 16, y: 8, width: 48, height: 8, rx: 1, fill: pri })
            );
            return 2;
        }
        if (hdr === "floating_pill") {
            svg.append(
                svgEl("rect", { x: 18, y: 10, width: 284, height: 20, rx: 10, fill: surf }),
                svgEl("rect", { x: 26, y: 16, width: 42, height: 8, rx: 4, fill: pri })
            );
            return 12;
        }
        if (hdr === "editorial_split") {
            svg.append(
                svgEl("rect", { x: 0, y: 0, width: 320, height: 32, fill: surf }),
                svgEl("rect", { x: 132, y: 7, width: 56, height: 8, rx: 1, fill: text }),
                svgEl("line", { x1: 24, y1: 21, x2: 296, y2: 21, stroke: acc, "stroke-width": 1 })
            );
            return 1;
        }
        svg.append(
            svgEl("rect", { x: 0, y: 0, width: 320, height: 24, fill: surf }),
            svgEl("rect", { x: 16, y: 8, width: 48, height: 8, rx: 3, fill: pri })
        );
        return 6;
    }

    function appendHeroSvg(svg, hero, surf, pri, acc) {
        if (hero === "bento_mosaic") {
            svg.append(
                svgEl("rect", { x: 18, y: 38, width: 174, height: 68, rx: 12, fill: surf }),
                svgEl("rect", { x: 198, y: 38, width: 104, height: 68, rx: 12, fill: acc, opacity: "0.22" })
            );
            return;
        }
        if (hero === "editorial_lookbook") {
            svg.append(
                svgEl("rect", { x: 18, y: 40, width: 142, height: 64, rx: 1, fill: surf }),
                svgEl("rect", { x: 168, y: 40, width: 134, height: 64, rx: 1, fill: pri, opacity: "0.24" })
            );
            return;
        }
        if (hero === "wcag_clean") {
            svg.append(
                svgEl("rect", {
                    x: 18, y: 34, width: 284, height: 70, rx: 2,
                    fill: surf, stroke: pri, "stroke-width": 2,
                }),
                svgEl("rect", { x: 204, y: 46, width: 84, height: 46, rx: 2, fill: pri, opacity: "0.18" })
            );
            return;
        }
        svg.append(
            svgEl("rect", { x: 18, y: 34, width: 284, height: 70, rx: 8, fill: surf }),
            svgEl("rect", { x: 202, y: 44, width: 88, height: 50, rx: 6, fill: pri, opacity: "0.18" })
        );
    }

    /**
     * Builds an accessible miniature SVG preview summarizing a storefront theme's layout and palette.
     */
    function buildThemeThumbnailSvg(theme) {
        const helpers = globalThis.AmmonlyStorefrontThemeStudioControls || {};
        const cfg = helpers.parseJson ? helpers.parseJson(theme.style_config_json) : {};
        const toHexFn = helpers.toHex || ((v, fb) => v || fb);
        const isWcag = cfg.preset === "wcag-aaa" || cfg.hero_variant === "wcag_clean";
        const [bg, surf, text] = resolveThumbPalette(isWcag, (cfg.theme_mode || "light") === "dark");
        const pri = toHexFn(theme.color_primary, "#0284c7");
        const acc = toHexFn(theme.color_accent, "#38bdf8");
        const svg = svgEl("svg", { viewBox: "0 0 320 180", class: "sf-studio-thumb", "aria-hidden": "true" });
        svg.appendChild(svgEl("rect", { x: 0, y: 0, width: 320, height: 180, fill: bg }));
        const hdr = String(theme.header_variant || cfg.header_variant || "sticky");
        const rad = appendHeaderSvg(svg, hdr, surf, pri, acc, text, isWcag);
        appendHeroSvg(svg, String(cfg.hero_variant || "clean_commerce"), surf, pri, acc);
        svg.append(
            svgEl("rect", { x: 30, y: 52, width: 96, height: 10, rx: 2, fill: text }),
            svgEl("rect", { x: 30, y: 68, width: 64, height: 6, rx: 2, fill: acc }),
            svgEl("rect", { x: 30, y: 82, width: 52, height: 12, rx: rad, fill: pri })
        );
        for (let i = 0; i < 4; i++) {
            const x = 18 + i * 73;
            const cardAttrs = isWcag
                ? { x, y: 116, width: 65, height: 52, rx: rad, fill: surf, stroke: text, "stroke-width": 1.5 }
                : { x, y: 116, width: 65, height: 52, rx: rad, fill: surf };
            svg.append(
                svgEl("rect", cardAttrs),
                svgEl("rect", { x: x + 6, y: 122, width: 53, height: 26, rx: rad, fill: pri, opacity: "0.14" }),
                svgEl("rect", { x: x + 6, y: 154, width: 34, height: 6, rx: 2, fill: text, opacity: "0.7" })
            );
        }
        return svg;
    }

    globalThis.AmmonlyStorefrontThemeStudioThumb = { buildThemeThumbnailSvg };
})();
