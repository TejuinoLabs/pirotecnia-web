import { defineConfig } from "vite";
import laravel from "laravel-vite-plugin";
import tailwindcss from "@tailwindcss/vite";

export default defineConfig({
    plugins: [
        tailwindcss(),
        laravel({
            input: ["resources/css/promotions.css", "resources/js/promotion-builder.js", "resources/css/request-collaboration.css", "resources/js/request-customer.js", "resources/css/app.css", "resources/css/cashier-pos.css", "resources/js/app.js", "resources/css/public-site.css", "resources/js/public-site.js", "resources/js/public-catalog.js", "resources/css/website-admin.css", "resources/css/product-labels.css", "resources/js/product-labels.js"],
            refresh: true,
        }),
    ],
});
