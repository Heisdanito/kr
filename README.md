# KB-obj — POS Backend

A small, production-shaped **PHP + MySQL** REST API for a point-of-sale system:
user authentication, product/inventory management, and sales recording with
atomic stock updates.

No framework, no Composer dependencies required — just PHP 8.1+ and MySQL.

## Features

- **Auth** — register & login with `password_hash`; opaque bearer tokens
  (only the SHA-256 hash is stored) with configurable expiry.
- **Products** — full CRUD, SKU uniqueness, search, stock & active flag.
- **Sales** — record a receipt with multiple line items in a single DB
  transaction: validates stock, locks rows to prevent overselling, captures
  the price at sale time, decrements inventory, and computes totals.
- **Safe by default** — PDO prepared statements everywhere, JSON errors,
  a global exception handler.

## Requirements

- PHP 8.1+ with `pdo_mysql`
- MySQL 8+ (or MariaDB 10.4+)

## Quick start (zero-config, SQLite)

Want to try it in 15 seconds with no MySQL server? Use the built-in SQLite
dev mode — the database file and tables are created automatically:

```bash
echo "DB_CONNECTION=sqlite" > .env
php -S localhost:8000 -t public public/index.php
# open http://localhost:8000/  → register, add products, make sales
```

## Setup (MySQL, production)

```bash
# 1. Create the database and tables
mysql -u root -p < database/schema.sql

# 2. Configure credentials
cp .env.example .env      # then edit .env

# 3. Run the app (index.php is the router script)
php -S localhost:8000 -t public public/index.php

# (optional) seed a demo admin + a few products
php database/seed.php
```

Open the **web POS** at `http://localhost:8000/` (login → add product →
make a sale), or call the JSON API directly under `/api/...`.

## API

All product and sales endpoints require an `Authorization: Bearer <token>`
header. Get a token from `/api/register` or `/api/login`.

| Method | Path                | Description                     |
| ------ | ------------------- | ------------------------------- |
| POST   | `/api/register`     | Create an account, returns token|
| POST   | `/api/login`        | Log in, returns token           |
| GET    | `/api/me`           | Current user                    |
| POST   | `/api/logout`       | Revoke the current token        |
| GET    | `/api/products`     | List products (`?search=`)      |
| POST   | `/api/products`     | Add a product                   |
| GET    | `/api/products/{id}`| Get one product                 |
| PUT    | `/api/products/{id}`| Update a product                |
| DELETE | `/api/products/{id}`| Delete a product                |
| GET    | `/api/sales`        | List recent sales               |
| POST   | `/api/sales`        | Record a sale                   |
| GET    | `/api/sales/{id}`   | Full receipt with line items    |
| GET    | `/api/reports/summary`      | Totals: overall + today + product count |
| GET    | `/api/reports/best-sellers` | Top products by units sold (`?limit=`)  |
| GET    | `/api/reports/low-stock`    | Products at/below a stock threshold (`?threshold=`) |
| GET    | `/api/account`      | Current user's coin balance + purchase history |
| POST   | `/api/buy`          | Buy coins: `{product_id, quantity}` → amount = price×qty |

### Coin buying flow (web UI)

The frontend at `/` is account-gated:

- **Logged out** — no balance or amounts are shown; you only see login/register.
- **Logged in** — your **coin balance** and purchase history load from
  `/api/account`, and a **Buy coins** button opens the buy screen.
- **Buy screen** — pick a coin and a quantity; the **amount to pay updates
  live** (coin price × quantity). Confirming calls `POST /api/buy`, which
  records the purchase, decrements supply, and credits your coin balance.
- Admins additionally get an **Add a coin** panel.

## Tests

A dependency-free end-to-end suite boots its own throwaway SQLite server and
exercises auth, products, sales and reports:

```bash
php tests/api_test.php     # exit 0 = all passed
```

### Examples

```bash
# Register
curl -s localhost:8000/api/register -d '{"name":"Kojo","email":"kojo@shop.com","password":"secret123","role":"admin"}'

# Login
TOKEN=$(curl -s localhost:8000/api/login -d '{"email":"kojo@shop.com","password":"secret123"}' | php -r 'echo json_decode(stream_get_contents(STDIN),true)["token"];')

# Add a product
curl -s localhost:8000/api/products -H "Authorization: Bearer $TOKEN" \
  -d '{"sku":"SKU-001","name":"Coca-Cola 50cl","price":5.00,"stock":100}'

# Make a sale
curl -s localhost:8000/api/sales -H "Authorization: Bearer $TOKEN" \
  -d '{"items":[{"product_id":1,"quantity":3}]}'
```

## Project layout

```
public/index.php          Front controller + router
src/Database.php          PDO connection
src/Response.php          JSON response helpers
src/Auth.php              Token issuing & verification
src/Controllers/          Auth, Product, Sale controllers
config/config.php         Env-driven configuration
database/schema.sql       MySQL schema
database/seed.php         Optional demo data
```

## Security notes

- Passwords are hashed with `password_hash` (bcrypt/argon default).
- Tokens are random 256-bit values; only their hash is stored.
- Every query uses prepared statements.
- Copy `.env.example` → `.env`; `.env` is git-ignored so secrets stay local.
