# Scenario 13: AI agents over MCP

**Shows:** an AI agent works with the shop through eMCP, the MCP endpoint
`http://localhost:8621/mcp/content`, with a personal access token. It sees the same health,
deliveries, mappings, payments and Dolibarr state as the manager. Token scopes decide what it
may change: the shop manager's token reads and calls read tools, and a write tool is refused.

The client here is the official **MCP Inspector** (v2.17.0), as a web UI on port 8626 and as a
CLI in the same container.

**Needs:** a running stand. `bin/demo.sh credentials` prints the Inspector URL with its API
token (`MCP_INSPECTOR_API_TOKEN=...`) and the two eMCP tokens:

```
  token admin    <token>  (mcp:read mcp:call mcp:write)
  token manager  <token>  (mcp:read mcp:call)
```

The seed wrote both into the Inspector's catalogue as the servers `evo-shop-admin` and
`evo-shop-manager`. Without a token the endpoint answers **401** (`bin/demo.sh verify`:
`eMCP (no token) http://localhost:8621/mcp/content (HTTP 401)`).

## Steps

1. **Open the Inspector.** Open the URL from `bin/demo.sh credentials`:
   `http://localhost:8626/?MCP_INSPECTOR_API_TOKEN=<inspector token>`. The two servers
   `evo-shop-admin` and `evo-shop-manager` are preconfigured, both streamable HTTP to
   `http://localhost:8621/mcp/content`. Connect to one and list its tools. The steps below do
   the same with the Inspector's CLI, which reads the same catalogue:

   ```bash
   bin/demo.sh compose exec -T inspector mcp-inspector --cli --method servers/list
   ```

   ```
   {
     "servers": [
       { "name": "evo-shop-admin",   "type": "streamable-http", "detail": "http://localhost:8621/mcp/content" },
       { "name": "evo-shop-manager", "type": "streamable-http", "detail": "http://localhost:8621/mcp/content" }
     ]
   }
   ```

   Every CLI call first prints five `[mcp-inspector]` lines on stderr: the container has no OS
   keychain, so the Inspector keeps its secrets in a file. Add `2>/dev/null` to hide them.

2. **List the tools.**

   ```bash
   bin/demo.sh compose exec -T inspector mcp-inspector --cli --server evo-shop-manager --method tools/list
   ```

   The answer is JSON, `{"tools": [...]}` with 78 tools, each with its title, description and
   input schema. It ends with a line `Schema portability: 0 errors, 106 warnings across 16
   tools.` `bin/demo.sh verify` sums it up per package:

   ```
   == MCP Inspector (CLI mode of the same Inspector, servers from its catalogue)
     manager  78 tools
              afina      afina.health afina.connection.list afina.delivery.list afina.delivery.get afina.consumer.list afina.mapping.list afina.payment.list afina.operation.list afina.consumer.pause afina.consumer.resume afina.delivery.retry afina.mapping.save afina.operation.run afina.delivery.ignore afina.mapping.delete afina.scommerce.payment_method.list afina.scommerce.payment_method.add
              adolibarr  adolibarr.status adolibarr.unmapped adolibarr.lookup adolibarr.order adolibarr.mapping.save adolibarr.export.retry
              avoucher   avoucher.giftcards avoucher.promos avoucher.promo.stats avoucher.giftcard.resend avoucher.promo.create avoucher.promo.disable avoucher.giftcard.void
     admin    78 tools
              ...the same list
   ```

   Both tokens see the same 78 tools, the write tools included: 17 `afina.*`, 6 `adolibarr.*`,
   7 `avoucher.*`, 14 `evo.*` (eMCP's content tools), 13 `amount.*`, 11 `aimage.*` and 10
   `adataforseo.*`. The tools carry
   MCP annotations, for example:
   - read only: `afina.health`, `afina.payment.list`, `adolibarr.status`, `adolibarr.order`,
     `avoucher.giftcards`;
   - destructive: `afina.delivery.ignore`, `afina.mapping.delete`, `avoucher.giftcard.void`.

   The scope is enforced when a tool is called (step 5).

3. **Call a read tool.**

   ```bash
   bin/demo.sh compose exec -T inspector mcp-inspector --cli --server evo-shop-manager --method tools/call --tool-name afina.health
   ```

   ```
   {
     "content": [ { "type": "text", "text": "{\"version\":\"dev-main\", ...}" } ],
     "structuredContent": {
       "version": "dev-main",
       "workers": [ { "worker": "deliver", "age_seconds": 8, "stale": false, ... },
                    { "worker": "jobs", "age_seconds": 4, "stale": false, ... } ],
       "worker_state": { "deliver": "running", "jobs": "running" },
       "queue": { "queued": 0, "retry": 0, "running": 0, "dead": 0, "history_pending": 0 },
       "lag_seconds": 0,
       "paused_consumers": [],
       "errors": { "hours": 24, "dead": 0, "by_code": [], "by_consumer": [] },
       "scommerce": { "adapter": true, "payment_methods": true },
       "finance": true,
       "remote_transport": false
     },
     "isError": false
   }
   ```

   This is the manager's **Overview** tab as data ([scenario 12](12-afina-manager-module.md)).
   `adolibarr.status` reports the Dolibarr connection and what the export does:

   ```
   "dolibarr": { "status": "active", "reachable": true, "version": "20.0.4", ... },
   "consumer": { "id": "adolibarr/<uuid>/test/orders.v1", "registered": true,
                 "deliveries": { "queued": 0, "running": 0, "retry": 0, "dead": 0, "succeeded": N } },
   "export":   { "export_on": "payment_captured", "paid_statuses": [3], "auto_validate": true,
                 "unmapped_line": "fail", "total_mismatch": "adjustment_line", "tax_mode": "mapping",
                 "prices_include_tax": true, "currency": "EUR", "voucher_skus": ["GIFT-*"] }
   ```

4. **Call a tool with arguments.** Arguments are `--tool-arg key=value` pairs. Use the sCommerce
   order id, the `#<id>` that `bin/demo.sh order` prints:

   ```bash
   bin/demo.sh compose exec -T inspector mcp-inspector --cli --server evo-shop-manager --method tools/call --tool-name adolibarr.order --tool-arg order=<id>
   ```

   ```
   "structuredContent": {
     "order": "<id>",
     "state": "exported",
     "export":   { "dolibarr_order_id": <n>, "ref": "SO<yymm>-<nnnn>", "state": "validated", "verified": true, "adopted": false },
     "dolibarr": { "id": <n>, "ref": "SO<yymm>-<nnnn>", "status_label": "validated",
                   "total_ht": "14.00000000", "total_tva": "2.80000000", "total_ttc": "16.80000000", "lines": 2 },
     "deliveries": [ { "status": "succeeded", "attempts": 2, "error_code": null,
                       "outcome": { "state": "validated", "outcome": "exported", "ref": "SO<yymm>-<nnnn>" } } ]
   }
   ```

   Other useful read tools:
   - `adolibarr.unmapped`, the missing mappings with a hint for the agent
     ([scenario 4](04-unmapped-product.md));
   - `afina.scommerce.payment_method.list` ([scenario 6](06-payment-method-choice.md));
   - `afina.payment.list --tool-arg order=<id>`;
   - `avoucher.promo.stats`.

5. **A write tool is refused for the manager token.** The manager token has `mcp:read mcp:call`
   but not `mcp:write`. Try to save the vase's mapping from scenario 4. The value is the numeric
   Dolibarr product id of `VASE-STONE` (`8` on a freshly seeded stand; `bin/demo.sh map` prints
   it as `#<n>`):

   ```bash
   bin/demo.sh compose exec -T inspector mcp-inspector --cli --server evo-shop-manager --method tools/call --tool-name adolibarr.mapping.save --tool-arg domain=product_sku key=HOME-VASE value=8 reason=demo
   ```

   ```
   {"error":{"code":"auth_required","message":"Error POSTing to endpoint: {\"error\":{\"code\":\"scope_denied\",\"message\":\"Scope denied\",\"trace_id\":\"<uuid>\"}}","status":403}}
   ```

   eMCP answers **403** `scope_denied`, and the CLI exits with code 3. Nothing was saved:
   `bin/demo.sh unmap HOME-VASE` still prints `aFina: no product_sku mapping for HOME-VASE`.

6. **A ref instead of the id is refused, with the id suggested.** The `evo-shop-admin` token
   carries `mcp:write`, so its write calls really change the stand. A value that fails the check
   changes nothing, though. Save the vase's mapping with its Dolibarr ref (the connection id is in
   `afina.connection.list`, and in the consumer names as `adolibarr/<uuid>/...`):

   ```bash
   bin/demo.sh compose exec -T inspector mcp-inspector --cli --server evo-shop-admin --method tools/call --tool-name afina.mapping.save --tool-arg connection=<uuid> domain=product_sku key=HOME-VASE value=VASE-STONE "reason=Vase is VASE-STONE in Dolibarr"
   ```

   ```
   "isError": true
   {"ok":false,"error":"afina.mapping_invalid","message":"Enter the numeric Dolibarr id, not the ref or code: product 8 has the ref or code VASE-STONE.",
    "status":422,"errors":{"value":["..."]},"suggested_value":8}
   ```

   aDolibarr asked Dolibarr and found the product the ref belongs to. The agent shows
   `suggested_value` to the owner instead of saving it unasked. `adolibarr.mapping.save` gives
   the same answer, because both tools and the manager form share one check. With `value=8` the
   save succeeds:

   ```
   {"mapping": {"domain": "product_sku", "key": "HOME-VASE", "source": "", "revision": 1}, "requeued": 0, "still_dead": 0}
   ```

   That one did change the stand. `bin/demo.sh unmap HOME-VASE` puts scenario 4 back.

## Why it holds

- **Scopes on the token.** eMCP checks the token's scopes when a tool is called, not when tools
  are listed. The shop manager's token lacks `mcp:write`, so a write tool fails with HTTP 403
  `scope_denied`.
- **Values are checked before they are saved.** aDolibarr implements aFina's mapping value
  check, so an agent cannot store a ref, a code or an id Dolibarr does not have. It gets the
  reason and, where one exists, the id to suggest.
- **Same data as the manager.** The tools read aFina's, aDolibarr's and aVoucher's own records.
  `afina.health` matches the **Overview** tab, `adolibarr.order` matches `bin/demo.sh status`.
- **Tokens are personal.** Each token belongs to an EVO user (`admin`, `manager`). Users manage
  their tokens in the manager under **Tools > MCP tokens**.
