import { defineConfig } from "vite";
import laravel from "laravel-vite-plugin";
import tailwindcss from "@tailwindcss/vite";

export default defineConfig({
    plugins: [
        tailwindcss(),
        laravel({
            input: ["resources/css/experience-editor.css", "resources/js/experience-editor.js", "resources/css/home.css", "resources/js/home.js", "resources/css/portfolio-gallery.css", "resources/js/portfolio-gallery.js", "resources/css/product-content.css", "resources/js/product-content-viewer.js", "resources/js/organizer-flow.js", "resources/css/package-showcase.css", "resources/js/package-showcase.js", "resources/js/website-preview.js", "resources/css/website-manager.css", "resources/js/event-organizer.js", "resources/css/promotions.css", "resources/js/promotion-builder.js", "resources/css/request-collaboration.css", "resources/js/request-customer.js", "resources/css/app.css", "resources/css/cashier-pos.css", "resources/js/app.js", "resources/css/public-site.css", "resources/js/public-site.js", "resources/js/public-catalog.js", "resources/css/website-admin.css", "resources/css/product-labels.css", "resources/js/product-labels.js"],
            refresh: true,
        }),
    ],
});
