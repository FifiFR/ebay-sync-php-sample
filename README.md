# eBay Sync (PHP / Laravel code sample)

This is an extract from Create My Website, a Laravel SaaS for online shops. It sends a shop's catalogue to the merchant's own eBay account, keeps price and stock up to date, imports eBay orders, and sends tracking numbers back to eBay.

It is a code sample, not a package. **It does not run on its own**: the shop models, the order services, the shop journal, the routes and the Laravel application stay in the private project.

## eBay APIs used

- **OAuth 2.0**: seller consent, token refresh, application tokens
- **Inventory API** (REST): inventory items, item groups for variations, offers, publish and withdraw, bulk price and quantity updates
- **Account API** (REST): payment, return and shipping policies
- **Taxonomy API** (REST): category suggestions and required item specifics
- **Fulfillment API** (REST): orders and shipment tracking
- **Identity API** (REST): name of the connected seller account
- **Notification API** (REST): public key used to check signed notifications
- **Trading API** (XML): one call only, `GeteBayDetails`, to list shipping services

Listings are created with the Inventory API. The code does not use eBay's newer Listing API. It targets the eBay France marketplace.

## Where to start

1. `Services/Ebay/EbayCatalogSync.php`: the main flow. Batches of 25, one result per SKU, variations, withdrawals.
2. `Services/Ebay/EbayListingBuilder.php`: turns a product into eBay data (price, quantity, variations, item specifics). It makes no network calls.
3. `Services/Ebay/EbayOrderSync.php`: imports paid orders and sends tracking numbers.
4. `Services/Ebay/EbayAccountDeletionService.php`: checks eBay's signature before erasing personal data.
5. `tests/Unit/Ebay/EbaySyncTest.php`: runs the real migrations on in-memory SQLite, against a fake eBay.

## Tests

The tests need the parent application. They use no real database and no network. When this extract was prepared, all 32 passed.

## What was removed

- Competitor price tracking: its pricing mode, settings, Browse API calls and database migration. One small keyword helper was moved from there into `EbayTaxonomyService`.
- Buyer messages and customer support, including the generic Trading API call they used.
- Publishing through a browser.
- One test about the project's internal tool declarations.
- Screens, routes, translations, internal documents and deployment files.
- Shop names in comments. Shop IDs, names and addresses in the tests are made up.

## Notes

- Code comments and test names are in French.
- Built with the help of Claude Code.

Copyright Philippe Bécué. All rights reserved. Shared for review only.
