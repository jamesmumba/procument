# Procurement Platform

A PHP and MySQL application that takes a purchase from request to delivery: requisitions, approvals, purchase orders, receiving, stock, vendors, budgets and reports.

Needs PHP 7.4 or later (with `pdo_mysql`, `mbstring` and `iconv`) and MySQL 5.7 or later, or MariaDB.

## Install

1. Create and load the database:

   ```bash
   mysql -u root -p -e "CREATE DATABASE procurement_platform CHARACTER SET utf8mb4"
   ```

   ```bash
   mysql -u root -p procurement_platform < schema.sql
   ```

2. Copy the settings file and edit it:

   ```bash
   cp config/local.example.php config/local.php
   ```

   Environment variables with the same names take priority.

3. Open the site and sign in with a demo account. **Change every demo password, or deactivate the accounts, before real use.**

   | Username | Role | Password |
   |---|---|---|
   | admin, admin2 | Admin | password123 |
   | cpo1 | Chief Procurement Officer | password123 |
   | inventory1 | Inventory Manager | password123 |
   | requester1 | Requester | password123 |

4. Set up the scheduled jobs in [NOTIFICATION_SETUP.md](NOTIFICATION_SETUP.md).

The `.htaccess` files need Apache with `AllowOverride All` and `mod_rewrite`. On nginx, do the same by hand:

```nginx
location ~ ^/(config|includes|auth|cron|migrations|tests|\.git)(/|$) { return 404; }
location ~ \.(sql|md|log)$ { return 404; }
location /api/ { try_files $uri /api/index.php?$query_string; }
```

## Upgrade an existing database

Back up first. The script can be run more than once.

```bash
mysqldump -u root -p procurement_platform > backup.sql
```

```bash
php migrations/migrate.php
```

It adds the new tables, removes passwords from old audit entries, restores missing links, and places all existing stock at the first active location. Use transfers to spread it out.

## How it works

**Approvals.** Each active approval rule that covers a requisition's total adds one level, lowest minimum first. The first response at a level decides it. Out of the box the CPO approves everything, and an admin also approves totals above K1,000,000. Nobody can approve their own request, admins included. If a rule's role has nobody else available, admins are asked. Rules are under Admin Panel > Approval rules.

**Budgets.** Final approval commits the amount to this year's budget for the cost centre, then the department, then a general budget. `BUDGET_ENFORCEMENT` can be `warn` (default), `block` or `off`. Cancelling releases the amount. Closing a part-delivered order keeps only what arrived.

**Stock.** Stock is held per location. Every change goes through `moveStock()`, which updates the location, the item total and the history together. An item's stock cannot be typed over; use an adjustment.

**Vendor scores.** Once goods have been received, the figures come from actual deliveries: 60% on-time orders and 40% accepted goods. Until then the figures entered by hand are used.

**Deactivating.** Vendors are deactivated, not deleted. Users can only be deleted if they have no history.

## API

JSON, under `/api`, using the website's session cookie. Send writes as `application/json`.

| Method | Path |
|---|---|
| POST | `auth/login`, `auth/logout` |
| GET | `auth/user` |
| GET | `vendors/list`, `vendors/get?id=` |
| POST / PUT / DELETE | `vendors/create`, `vendors/update?id=`, `vendors/delete?id=` |
| GET | `requisitions/list`, `requisitions/get?id=` |
| POST / PUT | `requisitions/create`, `requisitions/update?id=`, `requisitions/submit?id=`, `requisitions/cancel?id=` |
| GET | `approvals/list` |
| POST | `approvals/approve?id=`, `approvals/reject?id=` |
| GET | `inventory/list`, `inventory/get?id=`, `analytics/summary` |

Lists take `page` and `limit` (100 at most). `requisitions/update` uses PUT; the other requisition writes use POST.

## Tests

The suite erases and recreates the database it uses, so its name must end in `_test`.

```bash
DB_USER=root DB_PASS=secret DB_NAME=procurement_test php tests/run.php
```

## Code layout

| Path | Contents |
|---|---|
| `*.php` | Pages |
| `includes/workflow.php` | Status changes and who may make them |
| `includes/requisitions.php`, `purchasing.php`, `stock.php`, `budgets.php`, `vendors.php` | Business rules, shared by pages and API |
| `includes/layout.php` | Menu, page frame and form helpers |
| `api/`, `cron/`, `migrations/`, `tests/` | API, scheduled jobs, upgrade script, tests |

## License

MIT
