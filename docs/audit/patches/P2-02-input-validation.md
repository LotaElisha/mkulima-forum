# P2-02: List parameters, id lookups and error text

Proposed in R0, not applied.

**Finding.** Several list endpoints pass `sort_by`, `sort_order` and `per_page` to the query unchecked. Verify looks up `orWhere('id', $string)` on a numeric column, which PostgreSQL rejects with an error. Report lookup uses `uuid` on models that have none. Some controllers return `$e->getMessage()` to the caller.

**Change**

```php
// app/Support/ListQuery.php
public static function sort(Request $r, array $allowed, string $default): array
{
    return [
        in_array($r->query('sort_by'), $allowed, true) ? $r->query('sort_by') : $default,
        $r->query('sort_order') === 'asc' ? 'asc' : 'desc',
    ];
}

public static function perPage(Request $r, int $default = 20): int
{
    return max(1, min(100, (int) $r->query('per_page', $default)));
}
```

- Use it in the marketplace, forum, logistics, admin and catalogue lists.
- Look up by uuid only: `where('uuid', $id)`, guarded by `Str::isUuid($id)`.
- Replace returned exception text with a translated message and the `X-Request-Id` value. The log keeps the detail.

**Test.** A data provider over every list route with an unknown column, `per_page=100000` and a non-numeric id: never a 500.
