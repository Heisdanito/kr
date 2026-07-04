-- KB-obj — Point of Sale backend schema (MySQL 8+)
-- Run:  mysql -u root -p < database/schema.sql

CREATE DATABASE IF NOT EXISTS kb_obj
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE kb_obj;

-- --------------------------------------------------------
-- Users (staff / shop owners who log in to make sales)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name          VARCHAR(120)    NOT NULL,
    email         VARCHAR(190)    NOT NULL,
    password_hash VARCHAR(255)    NOT NULL,
    role          ENUM('admin','cashier') NOT NULL DEFAULT 'cashier',
    coin_balance  INT             NOT NULL DEFAULT 0,   -- coins the user owns
    created_at    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB;

-- --------------------------------------------------------
-- API tokens (bearer tokens issued on login)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS api_tokens (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id    BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64)        NOT NULL,          -- sha256 of the raw token
    expires_at TIMESTAMP       NOT NULL,
    created_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_token_hash (token_hash),
    KEY idx_token_user (user_id),
    CONSTRAINT fk_token_user FOREIGN KEY (user_id)
        REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- --------------------------------------------------------
-- Products (catalogue / inventory)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS products (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    sku         VARCHAR(64)     NOT NULL,
    name        VARCHAR(190)    NOT NULL,
    description TEXT            NULL,
    price       DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
    stock       INT             NOT NULL DEFAULT 0,
    is_active   TINYINT(1)      NOT NULL DEFAULT 1,
    created_at  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_products_sku (sku)
) ENGINE=InnoDB;

-- --------------------------------------------------------
-- Sales (one row per transaction / receipt)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS sales (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id      BIGINT UNSIGNED NOT NULL,          -- cashier who made the sale
    reference    VARCHAR(40)     NOT NULL,          -- human-readable receipt no.
    total_amount DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
    created_at   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sales_reference (reference),
    KEY idx_sales_user (user_id),
    CONSTRAINT fk_sales_user FOREIGN KEY (user_id)
        REFERENCES users (id)
) ENGINE=InnoDB;

-- --------------------------------------------------------
-- Sale items (line items within a sale)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS sale_items (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    sale_id     BIGINT UNSIGNED NOT NULL,
    product_id  BIGINT UNSIGNED NOT NULL,
    quantity    INT             NOT NULL,
    unit_price  DECIMAL(12,2)   NOT NULL,           -- captured at time of sale
    line_total  DECIMAL(12,2)   NOT NULL,
    PRIMARY KEY (id),
    KEY idx_items_sale (sale_id),
    KEY idx_items_product (product_id),
    CONSTRAINT fk_items_sale FOREIGN KEY (sale_id)
        REFERENCES sales (id) ON DELETE CASCADE,
    CONSTRAINT fk_items_product FOREIGN KEY (product_id)
        REFERENCES products (id)
) ENGINE=InnoDB;
