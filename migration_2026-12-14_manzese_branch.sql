-- Z-Series POS — Incremental migration for live/production databases
-- Date: 2026-12-14
-- Adds: Manzese Branch module — its own products, customers, employees
-- (sales reps), sales/sale_items, debts, expenses and purchase orders.
--
-- Same isolation pattern as the Korosho module: Manzese Branch revenue,
-- stock, customers and costs live entirely in these manzese_* tables, so
-- they never mix with the main shop's products/sales/reports. The branch
-- sells only Z Series and Master 23 products (see MANZESE_PRODUCT_CATALOG
-- in config.php).
--
-- Run this ONCE against your Hostinger database (phpMyAdmin > SQL tab, or via SSH mysql client).
-- Do NOT import database.sql on top of a live database.
--
-- Safe to re-run if interrupted partway through.

CREATE TABLE IF NOT EXISTS manzese_products (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(200) NOT NULL,
  unit VARCHAR(30) DEFAULT 'pc',
  buying_price DECIMAL(12,2) NOT NULL DEFAULT 0,
  rejareja_price DECIMAL(12,2) NOT NULL DEFAULT 0,
  jumla_price DECIMAL(12,2) NOT NULL DEFAULT 0,
  stock INT DEFAULT 0,
  low_stock_threshold INT DEFAULT 10,
  status ENUM('active','inactive') DEFAULT 'active',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS manzese_customers (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  phone VARCHAR(20),
  location VARCHAR(200),
  total_purchases DECIMAL(15,2) DEFAULT 0,
  outstanding_debt DECIMAL(12,2) NOT NULL DEFAULT 0,
  status ENUM('active','inactive') DEFAULT 'active',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS manzese_employees (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  phone VARCHAR(30),
  status ENUM('active','inactive') DEFAULT 'active',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS manzese_sales (
  id INT AUTO_INCREMENT PRIMARY KEY,
  customer_id INT NULL,
  customer_name VARCHAR(150) DEFAULT 'Walk-in',
  sales_rep_id INT NULL,
  receipt_number VARCHAR(20) UNIQUE NOT NULL,
  price_type ENUM('rejareja','jumla') DEFAULT 'rejareja',
  subtotal DECIMAL(12,2) NOT NULL DEFAULT 0,
  discount DECIMAL(12,2) NOT NULL DEFAULT 0,
  total DECIMAL(12,2) NOT NULL DEFAULT 0,
  payment_method ENUM('cash','lipa','bank','debt') DEFAULT 'cash',
  cashier_id INT,
  status ENUM('completed','cancelled') DEFAULT 'completed',
  notes TEXT,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (cashier_id) REFERENCES users(id),
  FOREIGN KEY (customer_id) REFERENCES manzese_customers(id),
  FOREIGN KEY (sales_rep_id) REFERENCES manzese_employees(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS manzese_sale_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  sale_id INT NOT NULL,
  product_id INT NOT NULL,
  product_name VARCHAR(200),
  qty INT DEFAULT 1,
  unit_price DECIMAL(12,2),
  buying_price DECIMAL(12,2) NOT NULL DEFAULT 0,
  total DECIMAL(12,2),
  FOREIGN KEY (sale_id) REFERENCES manzese_sales(id),
  FOREIGN KEY (product_id) REFERENCES manzese_products(id)
);

CREATE TABLE IF NOT EXISTS manzese_debts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  customer_id INT,
  customer_name VARCHAR(150) NOT NULL,
  sale_id INT,
  amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0,
  balance DECIMAL(12,2) NOT NULL DEFAULT 0,
  description VARCHAR(500),
  debt_date DATE NOT NULL,
  due_date DATE,
  status ENUM('outstanding','partial','cleared') DEFAULT 'outstanding',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (customer_id) REFERENCES manzese_customers(id),
  FOREIGN KEY (sale_id) REFERENCES manzese_sales(id)
);

CREATE TABLE IF NOT EXISTS manzese_debt_payments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  debt_id INT NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  payment_method VARCHAR(20),
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (debt_id) REFERENCES manzese_debts(id)
);

CREATE TABLE IF NOT EXISTS manzese_expenses (
  id INT AUTO_INCREMENT PRIMARY KEY,
  description VARCHAR(255) NOT NULL,
  category ENUM('transport','utilities','staff','raw_materials','rent','maintenance','other') DEFAULT 'other',
  employee_id INT,
  amount DECIMAL(12,2) NOT NULL,
  expense_date DATE NOT NULL,
  recorded_by INT,
  notes TEXT,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (recorded_by) REFERENCES users(id),
  FOREIGN KEY (employee_id) REFERENCES manzese_employees(id)
);

CREATE TABLE IF NOT EXISTS manzese_purchase_orders (
  id INT AUTO_INCREMENT PRIMARY KEY,
  po_number VARCHAR(20) UNIQUE NOT NULL,
  supplier_name VARCHAR(200) NOT NULL,
  items TEXT NOT NULL,
  total_amount DECIMAL(12,2) DEFAULT 0,
  payment_terms VARCHAR(100),
  order_date DATE NOT NULL,
  expected_date DATE,
  status ENUM('pending','received','cancelled') DEFAULT 'pending',
  notes TEXT,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- After running this:
--   1. Go to Users and grant the "Manzese Branch" privilege to the accounts
--      that should work the branch.
--   2. Go to Manzese Branch > Inventory and add the branch's products
--      (pick from the Z Series / Master 23 list) with buying, rejareja and
--      jumla prices and opening stock.
