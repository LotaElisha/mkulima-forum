# P2-05: Search, prices and cache growth

Proposed in R0, not applied.

**Finding.** Many searches use `LIKE`, which is case-sensitive on PostgreSQL, so "mahindi" does not find "Mahindi". "Latest price" takes the highest id, so a late entry for an old date wins. Weather cache rows grow with every spelling of a place. `OfflineBundle` signs with a fallback key when none is set.

**Change**

- Use `whereLike($column, "%{$term}%")`, which is case-insensitive in Laravel, with `%` and `_` escaped.
- Latest price: `select distinct on (commodity, market) ... order by commodity, market, price_date desc, id desc`.
- Resolve a place to a `geo_units` id before caching, and delete weather rows older than 7 days daily.
- Fail with a configuration error when the bundle key is missing.

**Test.** Lower-case search finds a capitalised name; an older date entered later does not replace the newer price.
