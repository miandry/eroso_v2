# Eroso — API v3

REST JSON API for products, orders (boutique and sur commande), clients, livraisons and the caisse.

- Base URL: `http://eroso.local:8888` (local); production uses the same paths.
- Machine-readable spec: `GET /api/v3/openapi.json` (OpenAPI 3.0, can be imported into Postman, Insomnia or Swagger UI).
- This page: `GET /api/v3/docs`.

The API reuses the app's business rules: stock movements, attribute stock, avance limits, caisse entries, revision log, and role checks. A call through the API has the same effect as the same action in the app.

---

## 1. Authentication

```bash
# 1) Get a token (the same login as the app)
curl -s -X POST http://eroso.local:8888/api_solutions/user/login \
  -H 'Content-Type: application/json' \
  -d '{"name":"USER","pass":"PASSWORD"}'
# → {"token":"…64 chars…", …}

# 2) Send it on every call
export TOKEN=…
curl -s http://eroso.local:8888/api/v3/products -H "Authorization: Bearer $TOKEN"
```

Accepted headers: `Authorization: Bearer <token>` (recommended), `X-Api-Token: <token>`, or the `auth_token` cookie.

**Warning: one token per user.** Logging in creates a new token and invalidates the previous one, including the token the mobile app is using. For an integration (script, other site, ERP), create a **dedicated Drupal user** with the `content_editor` role, or `administrator` if needed, and use only that user's token.

### Roles

| Action | content_editor | administrator |
|---|---|---|
| Read products, orders, clients, livraisons | yes | yes |
| Create or edit a product, order, client, avance | yes | yes |
| Boutique statuses `livre_np` and `livre_p`; sur commande statuses `draft` and `payer_recue` | no | yes |
| Change a boutique line's quantity or a boutique total | no | yes |
| Delete a product, order or client; read the caisse | no | yes |

Any other role gets `403`.

---

## 2. Response format

Success:

```json
{ "data": { … } }                                          // one object
{ "data": [ … ], "meta": { "page": 0, "limit": 20, "total": 134 } }  // list
```

Error, always with an HTTP code ≥ 400:

```json
{ "error": "validation", "message": "Données invalides.", "fields": { "title": "obligatoire" } }
```

| HTTP | `error` | When |
|---|---|---|
| 400 | `bad_request` | Invalid query parameter |
| 401 | `unauthorized` | Missing, invalid or expired token |
| 403 | `forbidden` | Role not allowed |
| 404 | `not_found` | Unknown nid, or a nid of the wrong type |
| 409 | `duplicate`, `similar_orders`, `in_use` | Conflict; the body explains how to override it |
| 422 | `validation`, `unprocessable`, `unchanged` | Invalid data or a refused business rule |
| 501 | `not_implemented` | Unsupported operation |

Pagination: `?page=0&limit=20` (`limit` is at most 100). Dates are `YYYY-MM-DD`. `created` and `changed` are Unix timestamps. Amounts are in Ariary.

---

## 3. Products (`product` = boutique, `product_commande` = sur commande)

| Method | Path | Description |
|---|---|---|
| GET | `/api/v3/products` | List. Filters: `type` (product, product_commande), `q` (name, SKU or nid), `category` (id or exact name), `page`, `limit` |
| GET | `/api/v3/products/{nid}` | Detail, including description and taobao_url |
| POST | `/api/v3/products` | Create |
| PATCH | `/api/v3/products/{nid}` | Edit; only the fields you send change |
| DELETE | `/api/v3/products/{nid}` | Delete (admin). `409 in_use` if order lines use the product; add `?force=1` to delete anyway |

Body fields for POST and PATCH (all optional except `title` on create):

| Field | Type | Notes |
|---|---|---|
| `type` | `product` \| `product_commande` | Create only. Defaults to `product` |
| `title` | string | Must be unique across **both** catalogs (case, accents and spaces are ignored). Otherwise `409 duplicate` with the list; send `"allow_duplicate": true` to force |
| `sku` | string | |
| `price` | number | Sale price (`field_prix_vente`) |
| `prix_achat` | number | Purchase price (`field_price`) |
| `stock` | number | **Boutique only.** On create: opening stock. On PATCH: the target stock. The API records a stock movement (`in` or `out`) and never writes the field directly, so the stock history stays complete. `stock_reason` is optional |
| `category` | id or name | `category` vocabulary |
| `status` | `commande` \| `recue` \| `disponible` | |
| `description` | string | HTML allowed (basic_html) |
| `attributs` | array | `[{"name":"Couleur","values":["Rouge","Bleu"],"details":{"Rouge":{"price":16000,"stock":2}}}]` |
| `taobao_url` | string | Sur commande only; `https://` is added if missing |
| `media_id` | int | Existing image media |
| `image_base64` + `image_name` | string | New image (png, jpg or gif, 8 MB max); `data:image/…;base64,` is accepted |

```bash
# Create a boutique product with 5 in stock and an attribute
curl -s -X POST http://eroso.local:8888/api/v3/products \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"type":"product","title":"Sac cuir noir","sku":"SAC-001","price":15000,"prix_achat":9000,
       "stock":5,"category":"Bijoux","status":"disponible",
       "attributs":[{"name":"Couleur","values":["Noir","Marron"],"details":{"Noir":{"price":16000,"stock":3}}}]}'

# Set the stock to 2 and the price to 17,000
curl -s -X PATCH http://eroso.local:8888/api/v3/products/1678 \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"stock":2,"price":17000,"stock_reason":"Inventaire"}'

# Search
curl -s "http://eroso.local:8888/api/v3/products?type=product_commande&q=sac&limit=50" -H "Authorization: Bearer $TOKEN"
```

---

## 4. Orders

`{space}` = `boutique` (order_local, carts `cart`) or `commande` (order_commande, carts `cart_commande`).

| Method | Path | Description |
|---|---|---|
| GET | `/api/v3/orders` | List. Filters: `space` (defaults to boutique), `status`, `client` (sur commande: client nid or name; boutique: text of the notes or the parcel name), `q` (title, notes or nid), `date_from`, `date_to`, `page`, `limit` |
| GET | `/api/v3/orders/{space}/{nid}` | Detail: lines, parcel, livraisons, caisse entries, remaining balance |
| POST | `/api/v3/orders/{space}` | Create (same logic as /caisse-locale and /sur-commande/caisse) |
| PATCH | `/api/v3/orders/{space}/{nid}` | Edit simple fields |
| POST | `/api/v3/orders/{space}/{nid}/status` | Change status |
| POST | `/api/v3/orders/{space}/{nid}/avance` | Set the avance (creates a caisse entry) |
| POST | `/api/v3/orders/commande/{nid}/lines` | Add a line (**sur commande only**) |
| PATCH | `/api/v3/orders/{space}/{nid}/lines/{cart_nid}` | Edit a line's quantity or price |
| DELETE | `/api/v3/orders/{space}/{nid}/lines/{cart_nid}` | Delete a line |
| DELETE | `/api/v3/orders/{space}/{nid}` | Delete the order (admin). Boutique stock is put back; cart lines shared with another order are kept |

### Create

```json
{
  "items": [
    { "product_nid": 1678, "quantity": 2, "attributes": { "Couleur": "Rouge" } },
    { "product_nid": 1610, "quantity": 1, "price": 195000 }
  ],
  "notes": "Client : Rakoto — Tél. 0340000001",
  "status": "sortie",
  "avance": 0,
  "colis_nom": "Rakoto", "colis_contact": "0340000001", "colis_adresse": "Lot II A 12",
  "frais_livraison": 3000
}
```

- `items[].product_nid` must be a `product` for boutique and a `product_commande` for commande.
- `items[].price` is optional. Without it, the server uses the chosen attribute's price, otherwise the product's sale price.
- `attributes` is required when the product has attributes, as in the app.
- Boutique: `status` = `sortie` (default) or `avance_payer`. Stock (product and attribute) goes down immediately; `422` if stock is short.
- Sur commande: `status` defaults to `draft`. `client_nid` links an existing client (create one first with `POST /api/v3/clients`). `client` (free text) is only added to the notes as "Client : …".
- `?check_similar=1`: if a similar order exists from the last 48 h (same items, same client and total, and so on), the call returns `409 similar_orders` with `matches`. Send it again with `"force": true` to create anyway.

```bash
curl -s -X POST "http://eroso.local:8888/api/v3/orders/commande?check_similar=1" \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"client_nid":1691,"items":[{"product_nid":1680,"quantity":2}],"notes":"via API"}'
```

### PATCH fields

`notes`, `colis_nom`, `colis_contact`, `colis_adresse`, `frais_livraison` (int), `date_paiement` (`YYYY-MM-DD` or null), `client_nid` (sur commande), `total` (boutique only, admin).

### Statuses

- Boutique: `demande_web`, `sortie`, `avance_payer`, `envoi_livreur`, `livre_np`\*, `livre_p`\*, `annuler`. `annuler` puts the stock back.
- Sur commande: `demande_web`, `draft`\*, `avance_payer`, `process_achat`, `transport_vers_mada`, `recue_a_mada`, `en_livraison`, `payer_recue`\*, `annuler`.
- \* = administrator only.

```bash
curl -s -X POST http://eroso.local:8888/api/v3/orders/boutique/1684/status \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -d '{"status":"envoi_livreur"}'
```

### Avance

`{"avance": 10000, "note": "Mvola"}` sets the **total** avance (not an amount to add). The API refuses an avance below 0, above the order total, on a cancelled order, or unchanged. A boutique order in `sortie` or a sur commande order in `draft` moves to `avance_payer`. The response includes `caisse_nid` (the entry created with status `en_confirmation`).

### Lines

```bash
# Sur commande: add 1 unit at 28,000
curl -s -X POST http://eroso.local:8888/api/v3/orders/commande/1693/lines \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"product_nid":1680,"quantity":1,"price":28000}'

# Edit a line: quantity and/or sale price; prix_achat (sur commande) updates the product's purchase price
curl -s -X PATCH http://eroso.local:8888/api/v3/orders/commande/1693/lines/1694 \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"quantity":3,"price":27000,"prix_achat":11000}'
```

Boutique: changing a quantity is admin-only and adjusts the stock. Adding a line to an existing sale returns `501`: create a new sale instead. Sur commande: deleting a line that would bring the total below the avance already paid is refused (`422`).

---

## 5. Clients

| Method | Path | Description |
|---|---|---|
| GET | `/api/v3/clients?q=` | Search by name, phone or address |
| GET | `/api/v3/clients/{nid}` | Detail plus the client's sur commande orders |
| POST | `/api/v3/clients` | `{"name","phone","adresse"}`. An existing phone number gives `409 duplicate`; send `allow_duplicate: true` to force |
| PATCH | `/api/v3/clients/{nid}` | `name`, `phone`, `adresse` |
| DELETE | `/api/v3/clients/{nid}` | Admin. `409 in_use` if orders reference the client; `?force=1` to delete anyway |

## 6. Livraisons (read-only)

| Method | Path | Description |
|---|---|---|
| GET | `/api/v3/livraisons?date_from=&date_to=&livreur=` | List, filtered on the delivery date |
| GET | `/api/v3/livraisons/{nid}` | Detail plus the orders in the livraison |

## 7. Caisse (read-only, admin)

`GET /api/v3/caisse?space=&status=&q=&date_from=&date_to=&page=&limit=` returns caisse entries. `meta` includes `total_montant` and `total_by_status`.

---

## 8. Quick example (bash)

```bash
B=http://eroso.local:8888
TOKEN=$(curl -s -X POST $B/api_solutions/user/login -H 'Content-Type: application/json' \
  -d '{"name":"api_bot","pass":"…"}' | python3 -c 'import sys,json;print(json.load(sys.stdin)["token"])')
H=(-H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json')

P=$(curl -s -X POST $B/api/v3/products "${H[@]}" -d '{"title":"Test sac","price":15000,"stock":3}' \
  | python3 -c 'import sys,json;print(json.load(sys.stdin)["data"]["nid"])')
O=$(curl -s -X POST $B/api/v3/orders/boutique "${H[@]}" -d "{\"items\":[{\"product_nid\":$P,\"quantity\":1}]}" \
  | python3 -c 'import sys,json;print(json.load(sys.stdin)["data"]["nid"])')
curl -s -X POST $B/api/v3/orders/boutique/$O/avance "${H[@]}" -d '{"avance":5000}'
curl -s $B/api/v3/orders/boutique/$O "${H[@]}"
```

## 9. Notes

- Maintenance mode: while it is on, the site answers `503` to every API call (v2 and v3).
- No CORS: calling the API from a browser on another domain needs CORS enabled in `services.yml`. Server-to-server calls (curl, PHP, Node) work as is.
- Code: `src/Controller/ApiV3/` (ApiV3Base, ProductsApiController, OrdersApiController, MiscApiController), routes `mz_eroso_v2.api_v3.*`.
