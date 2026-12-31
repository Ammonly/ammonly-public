/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file swagger-init.js
 * @description Initialization script for Swagger UI 5.36+ with multi-tier OpenAPI 3.1
 *   definition selection, live path/tag search filter, and non-persistent auth hygiene.
 */

const OAS_31_DIALECT = "https://spec.openapis.org/oas/3.1/dialect/base";

function parseDefinitions(raw) {
    if (!raw) {
        return null;
    }
    try {
        const parsed = JSON.parse(raw);
        return Array.isArray(parsed) && parsed.length > 0 ? parsed : null;
    } catch {
        return null;
    }
}

function buildSwaggerConfig(container, specUrl, urls) {
    const hasStandalone = typeof SwaggerUIStandalonePreset !== "undefined";
    const presets = [SwaggerUIBundle.presets.apis];
    if (hasStandalone) {
        presets.push(SwaggerUIStandalonePreset);
    }

    const config = {
        dom_id: "#swagger-ui",
        deepLinking: true,
        filter: true,
        docExpansion: "list",
        defaultModelsExpandDepth: 1,
        tryItOutEnabled: true,
        persistAuthorization: false,
        validatorUrl: null,
        unifiedJSONSchemaEnabled: true,
        jsonSchemaDialect: OAS_31_DIALECT,
        syntaxHighlight: {
            activated: true,
        },
        presets: presets,
        plugins: [SwaggerUIBundle.plugins.DownloadUrl],
        layout: hasStandalone ? "StandaloneLayout" : "BaseLayout",
    };

    if (urls) {
        config.urls = urls;
        const activeCode = container?.dataset?.activeTier || "panel";
        const matched = urls.find((item) => item.code === activeCode);
        if (matched) {
            config["urls.primaryName"] = matched.name;
        }
    } else {
        config.url = specUrl;
    }

    return config;
}

function initSwaggerUi() {
    const container = document.getElementById("swagger-ui");
    if (!container || typeof SwaggerUIBundle === "undefined") {
        return null;
    }

    const specUrl = container.dataset.specUrl || "/api/v1/panel/openapi.json";
    const urls = parseDefinitions(container.dataset.definitions);
    const config = buildSwaggerConfig(container, specUrl, urls);

    globalThis.ui = SwaggerUIBundle(config);
    return globalThis.ui;
}

if (typeof globalThis.addEventListener === "function") {
    globalThis.addEventListener("DOMContentLoaded", initSwaggerUi);
}

globalThis.AmmonlySwaggerInit = {
    parseDefinitions,
    buildSwaggerConfig,
    initSwaggerUi,
};
