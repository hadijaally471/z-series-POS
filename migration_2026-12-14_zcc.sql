-- Z-Series POS — Incremental migration for live/production databases
-- Date: 2026-12-14
-- Adds: Z Series Cleaning Company (ZCC) module — a service business, so
-- instead of a product POS it has:
--   * zcc_services        — price list (prices are only suggestions; every
--                           job's price can be typed freely)
--   * zcc_jobs            — a booked cleaning job, which is also its invoice
--                           (ZCC-INV-000001); status scheduled → in progress
--                           → completed / cancelled
--   * zcc_job_items       — services/lines on a job
--   * zcc_job_cleaners    — which cleaners go to which job (calendar)
--   * zcc_payments        — money received against a job, each with its own
--                           receipt (ZCC-RCT-000001); partial payments allowed
--   * zcc_supplies        — cleaning products kept in stock (Z Series or other)
--   * zcc_supply_movements— restocks and usage on jobs (so each job's real
--                           supply cost is known)
-- plus its own customers, employees (cleaners), expenses and purchase orders.
--
-- Fully isolated from the main shop, Korosho, Manzese and Bustani tables.
--
-- Run this ONCE against your Hostinger database (phpMyAdmin > SQL tab, or via SSH mysql client).
-- Do NOT import database.sql on top of a live database.
--
-- Safe to re-run if interrupted partway through.

CREATE TABLE IF NOT EXISTS zcc_customers (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  phone VARCHAR(30),
  location VARCHAR(200),
  notes VARCHAR(500),
  status ENUM('active','inactive') DEFAULT 'active',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS zcc_employees (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  phone VARCHAR(30),
  status ENUM('active','inactive') DEFAULT 'active',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS zcc_services (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  description VARCHAR(500),
  default_price DECIMAL(12,2) NOT NULL DEFAULT 0,
  price_unit VARCHAR(30) DEFAULT 'job',
  status ENUM('active','inactive') DEFAULT 'active',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS zcc_jobs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  invoice_number VARCHAR(20) UNIQUE NULL,
  customer_id INT NULL,
  client_name VARCHAR(150) NOT NULL,
  client_phone VARCHAR(30),
  location VARCHAR(255),
  job_date DATE NOT NULL,
  start_time TIME NULL,
  end_time TIME NULL,
  status ENUM('scheduled','in_progress','completed','cancelled') DEFAULT 'scheduled',
  subtotal DECIMAL(12,2) NOT NULL DEFAULT 0,
  discount DECIMAL(12,2) NOT NULL DEFAULT 0,
  total DECIMAL(12,2) NOT NULL DEFAULT 0,
  amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0,
  due_date DATE NULL,
  notes TEXT,
  created_by INT,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_zcc_jobs_date (job_date),
  FOREIGN KEY (customer_id) REFERENCES zcc_customers(id) ON DELETE SET NULL,
  FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS zcc_job_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  job_id INT NOT NULL,
  service_id INT NULL,
  description VARCHAR(255) NOT NULL,
  qty DECIMAL(10,2) NOT NULL DEFAULT 1,
  unit_price DECIMAL(12,2) NOT NULL DEFAULT 0,
  total DECIMAL(12,2) NOT NULL DEFAULT 0,
  FOREIGN KEY (job_id) REFERENCES zcc_jobs(id) ON DELETE CASCADE,
  FOREIGN KEY (service_id) REFERENCES zcc_services(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS zcc_job_cleaners (
  job_id INT NOT NULL,
  employee_id INT NOT NULL,
  PRIMARY KEY (job_id, employee_id),
  FOREIGN KEY (job_id) REFERENCES zcc_jobs(id) ON DELETE CASCADE,
  FOREIGN KEY (employee_id) REFERENCES zcc_employees(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS zcc_payments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  receipt_number VARCHAR(20) UNIQUE NULL,
  job_id INT NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  payment_method ENUM('cash','lipa','bank') DEFAULT 'cash',
  reference VARCHAR(100),
  received_by INT,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (job_id) REFERENCES zcc_jobs(id) ON DELETE CASCADE,
  FOREIGN KEY (received_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS zcc_supplies (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(200) NOT NULL,
  source ENUM('z_series','other') DEFAULT 'other',
  unit VARCHAR(30) DEFAULT 'pc',
  cost_price DECIMAL(12,2) NOT NULL DEFAULT 0,
  stock DECIMAL(10,2) NOT NULL DEFAULT 0,
  low_stock_threshold DECIMAL(10,2) NOT NULL DEFAULT 2,
  status ENUM('active','inactive') DEFAULT 'active',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS zcc_supply_movements (
  id INT AUTO_INCREMENT PRIMARY KEY,
  supply_id INT NOT NULL,
  job_id INT NULL,
  type ENUM('restock','usage') NOT NULL,
  qty DECIMAL(10,2) NOT NULL,
  unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0,
  note VARCHAR(255),
  recorded_by INT,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (supply_id) REFERENCES zcc_supplies(id) ON DELETE CASCADE,
  FOREIGN KEY (job_id) REFERENCES zcc_jobs(id) ON DELETE SET NULL,
  FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS zcc_expenses (
  id INT AUTO_INCREMENT PRIMARY KEY,
  description VARCHAR(255) NOT NULL,
  category ENUM('transport','utilities','staff','equipment','rent','maintenance','other') DEFAULT 'other',
  employee_id INT,
  amount DECIMAL(12,2) NOT NULL,
  expense_date DATE NOT NULL,
  recorded_by INT,
  notes TEXT,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (recorded_by) REFERENCES users(id),
  FOREIGN KEY (employee_id) REFERENCES zcc_employees(id)
);

CREATE TABLE IF NOT EXISTS zcc_purchase_orders (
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

-- A starter price list so the Services page isn't empty. Prices are only
-- suggestions — they're editable on every job, and on the Services page.
INSERT INTO zcc_services (name, description, default_price, price_unit)
SELECT 'Office Cleaning', 'General office cleaning', 0, 'job'
WHERE NOT EXISTS (SELECT 1 FROM zcc_services WHERE name = 'Office Cleaning');
INSERT INTO zcc_services (name, description, default_price, price_unit)
SELECT 'House Cleaning', 'Full house / apartment cleaning', 0, 'job'
WHERE NOT EXISTS (SELECT 1 FROM zcc_services WHERE name = 'House Cleaning');
INSERT INTO zcc_services (name, description, default_price, price_unit)
SELECT 'Carpet & Sofa Washing', 'Deep washing of carpets and sofas', 0, 'item'
WHERE NOT EXISTS (SELECT 1 FROM zcc_services WHERE name = 'Carpet & Sofa Washing');
INSERT INTO zcc_services (name, description, default_price, price_unit)
SELECT 'Tiles & Floor Scrubbing', 'Tiles, floors and bathrooms', 0, 'sqm'
WHERE NOT EXISTS (SELECT 1 FROM zcc_services WHERE name = 'Tiles & Floor Scrubbing');
INSERT INTO zcc_services (name, description, default_price, price_unit)
SELECT 'Post-Construction Cleaning', 'Cleaning after building / renovation', 0, 'job'
WHERE NOT EXISTS (SELECT 1 FROM zcc_services WHERE name = 'Post-Construction Cleaning');
INSERT INTO zcc_services (name, description, default_price, price_unit)
SELECT 'Fumigation', 'Pest control / fumigation', 0, 'job'
WHERE NOT EXISTS (SELECT 1 FROM zcc_services WHERE name = 'Fumigation');

-- After running this:
--   1. Go to Users and grant the "Z Series Cleaning (ZCC)" privilege.
--   2. ZCC > Cleaners: add the cleaners.  ZCC > Supplies: add cleaning
--      products with their cost and stock.  ZCC > Services: adjust names
--      and suggested prices.
