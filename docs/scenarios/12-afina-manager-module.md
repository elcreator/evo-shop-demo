# Scenario 12: the aFina manager module

**Shows:** what a shop manager sees of the integration layer, in the EVO manager:
- the health of the worker and the queue;
- the connections, every delivery with its error and remedy, the mappings, the payments with
  their facts, and the consumers.

The manager can repair what is broken (save a mapping, redeliver, pause history). They cannot
move money: the module offers no refund and no capture, and the shop manager gets no **Refund**
button on the order screen either. Refunds are the admin's ([scenario 15](15-card-and-sepa-refunds.md)).

**Needs:** a running stand. Sign-ins: `bin/demo.sh credentials`, lines `shop manager` and
`admin`. Manager pages carry a per-session token, so follow the clicks; do not bookmark the
URLs.

## Steps

1. **Sign in as the shop manager.** Open <http://localhost:8621/manager/> and sign in as
   `manager` with the password from `bin/demo.sh credentials`. This user has the role
   **Shop manager**.

2. **Open the module.** In the top menu choose **Modules > aFina**. The page *aFina ·
   Overview* opens, subtitled *Integrations with accounting, ERP and payment services*, with the
   tabs:

   **Overview · Connections · Deliveries · Mappings · Payments · Consumers**

3. **Overview.** On a healthy stand:

   ```
   Delivery worker (afina:deliver)        Running   Last run 7 s ago
   Background jobs (afina:jobs:drain)     Running   Last run 4 s ago
   Queue      Queued 0 · Waiting to retry 0 · Running 0 · Failed 0 · History backlog 0
   Failures in the last 24 h              0 failed
   Paused consumers                       No consumer is paused.
   Components
     aFina version                        dev-main
     aFina Finance (payments)             Yes
     sCommerce orders                     Yes
     sCommerce payment methods            Yes
     Hosted transport                     No
   ```

   While Dolibarr is down ([scenario 3](03-dolibarr-unreachable.md)), *Waiting to retry* shows
   the pending export and *Paused consumers* lists the `adolibarr/...` consumer (lane *Live*,
   reason *inactive*, *Paused at*, *Next probe*). On the site without sCommerce ([scenario 5](05-without-scommerce.md)),
   *Failed* `1` and *Failures by error code* `ORDER_SOURCE_MISSING`.

4. **Connections.** Three connections, provider, type, environment, account, status and
   whether credentials are present:

   ```
   dolibarr <uuid>   erp       test   demo-dolibarr    active   Credentials Present
   stripe   <uuid>   payment   live   acct_demo_shop   active   Credentials Present
   stripe   <uuid>   payment   test   acct_demo_shop   active   Credentials Present
   ```

   *Credentials and settings are stored encrypted and are never shown here.* Below them,
   **sCommerce payment methods** lists `card` and `sepa_debit` (provider `stripe`, positions 1
   and 2, *Enabled Yes*, *Checkout Available*) and says *Titles, order and on/off are edited in
   sCommerce* ([scenario 6](06-payment-method-choice.md)).

5. **Deliveries.** Every delivery of every event to every consumer, newest first, with filters
   for consumer, status, error code and order:

   ```
   Updated                   Consumer                               Event                              Status
   <time> UTC                adolibarr/<uuid>/test/orders.v1        PaymentCaptured payment:<uuid>     Delivered Attempts: 2
   <time> UTC                avoucher/test/giftcards.v1             PaymentCaptured payment:<uuid>     Delivered Attempts: 1
   <time> UTC                afina/scommerce/ledger.v1              PaymentCaptured payment:<uuid>     Delivered Attempts: 1
   ```

   **Details** opens the delivery: its consumer, status and attempts, and the event as observers
   see it, with personal data removed (`id`, `status`, `amount_minor`, `currency`,
   `occurred_at`, `environment`). A failed delivery carries its error code, a remedy in plain
   words, and the buttons **Retry** and **Close without delivery** (seen on the site without
   sCommerce, [scenario 5](05-without-scommerce.md)).

6. **Mappings.** Choose a connection (`dolibarr · test · demo-dolibarr`) and **Show**. The page
   explains: *Mappings tie site values (a SKU, a tax rate) to the values of the connected
   service. Saving a missing mapping retries the deliveries that failed on it.*
   - **Missing mappings**: *No failed delivery is waiting for a mapping*, or the failing key
     with a form to save it ([scenario 4](04-unmapped-product.md)).
   - **Mappings**: domain, site value, service value, revision and *Managed by*. On the stand
     that is `payment_method` card / giftcard / sepa_debit, `shipping_method`, `tax_rate`,
     `warehouse` and `voucher_product`. Each row has **Save mapping** (with *New service value*
     and *Reason*) and **Delete** (*Deliveries that need this mapping will fail until it is
     added again.*).
   - Every save is checked with Dolibarr first (aDolibarr implements aFina's mapping value
     check). A value Dolibarr does not have, or a ref or code typed instead of the numeric id, is
     not saved: the page says *Please check the form.* and names the id to use
     ([scenario 4](04-unmapped-product.md)).

7. **Payments.** *Payments as aFina recorded them, with the provider facts behind each one.
   Customer data is not shown.* Filters: order and status. Each payment shows:

   ```
   33.80 EUR · captured · Order <id>
   stripe · test · final · sepa_debit · <time> UTC · Provider id cs_test_...
   Authorized 0.00 EUR · Captured 33.80 EUR · Refunded 0.00 EUR
   <time> UTC   capture   33.80 EUR   captured   <event id>
   In connected services:  dolibarr  test  sales_order  <n>
   ```

   The refused guest order (filter *Order* `5`) reads
   `12.90 EUR · failed`, `stripe · live · final · card`, `Failed: invalid_return_url (create)`.

   **No refund or capture is offered here.** The tab has no button or form apart from **Filter**,
   for the shop manager and for `admin` alike. Refunds start on the order page in **Commerce**,
   where only `admin` has a **Refund** button ([scenario 15](15-card-and-sepa-refunds.md)).

8. **Consumers.** One block per consumer, with the events it receives, its environment, its
   counts and two lanes:

   ```
   adolibarr/<uuid>/test/orders.v1     Events: PaymentCaptured · Environment: test       Delivered: N
   afina/scommerce/ledger.v1           Events: PaymentCaptured · Environment: *          Delivered: N
   avoucher/live/giftcards.v1          Events: PaymentCaptured, OrderCreated, OrderUpdated · Environment: live
   avoucher/test/giftcards.v1          Events: PaymentCaptured, OrderCreated, OrderUpdated · Environment: test
   ```

   *Live: Running. Pauses by itself when the service reports that it is down.* *History:
   Running*, with a **Pause history** button and a *Reason* field. (While Dolibarr was down in
   scenario 3, the `adolibarr/...` live lane read *Paused · inactive · since &lt;time&gt; · Next
   probe: &lt;time&gt;* with a **Resume now** button, and the consumer counted *Waiting to
   retry: 1*. Resume now lifted the pause at once.)

## Admin and Shop manager

Sign out, sign in as `admin` and open **Modules > aFina** again. On the walk, all six tabs showed
the same content and the same buttons for both users: **Save mapping** and **Delete** on
Mappings, **Pause history** on Consumers, **Filter** elsewhere. The difference is in the rest of
the manager:

| | `admin` (Administrator) | `manager` (Shop manager) |
|---|---|---|
| aFina permissions (role rows) | `afina_view`, `afina_manage` | `afina_view`, `afina_manage` |
| `afina_refund` | assigned by the seed | not assigned |
| `afina_capture` | not assigned | not assigned |
| sCommerce money permissions | capture, refund, cancel, record | `scommerce_payment_record` only |
| **Commerce** tabs | Dashboard, Orders, Products, Attributes, Reviews, Payments, Deliveries, Settings | the same without **Settings** |
| Menus the shop manager lacks | | Extras, Backup, API Hub Manager, MCP settings, Manage Modules, Manage Categories, Plugins, Snippets, Template Variables, Roles, Permissions |

The shop manager keeps **Elements > Templates and Chunks**, **Manage Files**, **Users**, the
modules aFina, Commerce, aMount, aDataForSeo, AIMage and Documentation, and **MCP tokens**
(eMCP, [scenario 13](13-mcp-agents.md)).

## Why it holds

- The module reads aFina's own tables (connections, deliveries, mappings, payments, facts,
  consumers) and never shows credentials or customer data.
- Repairs act on the same records as the scenario commands. A mapping saved here retries the
  deliveries that failed on it, just like `bin/demo.sh map` in scenario 4.
- Money actions are separate permissions (`afina_refund`, `afina_capture`). The module offers
  none of them. aFina gives them to no role by itself; the stand's seed gives `afina_refund` to
  the Administrator role, for the **Refund** button on the order screen, and `afina_capture` to
  no role.
