import { performance } from "node:perf_hooks";
import { writeFile } from "node:fs/promises";
import {
    buildPresentationIndex,
    presentationEntry,
} from "../../resources/js/pos-catalog-ui.js";
const results = [],
    median = (a) => a.sort((x, y) => x - y)[Math.floor(a.length / 2)];
for (const size of [100, 500, 1000]) {
    const products = Array.from({ length: size }, (_, i) => ({
        id: i * 3 + 1,
        offers: [0, 1, 2].map((j) => ({
            product_id: i * 3 + j + 1,
            key: "unit",
            price_tier: "unit",
        })),
    }));
    const carts = Array.from({ length: 20 }, (_, account) =>
        Array.from({ length: 50 }, (_, i) => ({
            product_id: i + 1,
            price_tier: "unit",
            count: 1 + account,
        })),
    );
    const old = [],
        indexed = [];
    let checksum;
    for (let run = 0; run < 9; run++) {
        let sum = 0,
            start = performance.now();
        for (const cart of carts)
            for (const p of products)
                for (const o of p.offers)
                    sum +=
                        cart.find(
                            (l) =>
                                l.product_id === o.product_id &&
                                (l.price_tier || "unit") === o.price_tier,
                        )?.count || 0;
        const before = performance.now() - start;
        let checked = 0;
        start = performance.now();
        for (const cart of carts) {
            const index = buildPresentationIndex(cart);
            for (const p of products)
                for (const o of p.offers)
                    checked += presentationEntry(index, p, o).quantity;
        }
        const after = performance.now() - start;
        if (sum !== checked) throw Error("Counter mismatch");
        checksum = sum;
        if (run > 1) {
            old.push(before);
            indexed.push(after);
        }
    }
    results.push({
        products: size,
        accounts: 20,
        linesPerAccount: 50,
        oldMedianMs: median(old),
        indexedMedianMs: median(indexed),
        checksum,
    });
}
await writeFile(
    "/private/tmp/psr-ui2-performance.json",
    JSON.stringify(
        {
            scope: "Quantity projection only; not full DOM or network latency",
            results,
        },
        null,
        2,
    ),
);
console.log(JSON.stringify(results));
