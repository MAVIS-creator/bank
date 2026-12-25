-- CampusCart — Sample Seed Data (Classroom Demo Accounts & Products)
-- IMPORTANT: All accounts below are strictly non-real classroom test credentials.
--   Admin:      admin@campuscart.test  / Admin1234!
--   Customer 1: student@example.test   / Student1234!  (Account: 2026000002, PIN: 1234, Initial wallet: NGN 50,000.00)
--   Customer 2: ada@example.test       / Student1234!  (Account: 2026000003, PIN: 1234, Initial wallet: NGN 50,000.00)

USE `campuscart`;
SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- Categories
INSERT INTO `categories` (`id`, `name`, `slug`) VALUES
    (1, 'Electronics', 'electronics'),
    (2, 'Stationery', 'stationery'),
    (3, 'Accessories', 'accessories');

-- Products (matches Phase 1 catalogue; Product #2 has stock=1 for CSC 415 concurrency demonstration)
INSERT INTO `products` (`id`, `category_id`, `name`, `description`, `price_kobo`, `stock`, `icon`, `is_active`) VALUES
    (1, 1, 'Wireless headphones', 'Comfortable wireless listening.', 1200000, 8, '🎧', 1),
    (2, 1, 'Bluetooth speaker', 'The last-unit classroom test item.', 800000, 1, '🔊', 1),
    (3, 1, 'Wireless mouse', 'Compact and reliable.', 500000, 12, '🖱️', 1),
    (4, 2, 'Notebook set', 'Three ruled notebooks.', 250000, 20, '📓', 1),
    (5, 3, 'Campus backpack', 'Lightweight everyday backpack.', 1500000, 6, '🎒', 1),
    (6, 1, 'USB flash drive', '32 GB portable storage.', 450000, 10, '💾', 1);

-- Test Accounts (bcrypt cost 10 hashes)
INSERT INTO `users` (`id`, `name`, `email`, `password_hash`, `role`, `is_active`) VALUES
    (1, 'Store Administrator', 'admin@campuscart.test', '$2y$10$opONAbyXkwtzJ1Sc5SF8HObHVCmIIpfFsLEAfswzU5wnfj48OBaJm', 'admin', 1),
    (2, 'Chinedu Okafor', 'student@example.test', '$2y$10$yPBbixu5KiS3CCbc2HZYpOmbOMlJxkpHH0UOgN0LpWld/t2x23Imy', 'customer', 1),
    (3, 'Adaeze Nwosu', 'ada@example.test', '$2y$10$yPBbixu5KiS3CCbc2HZYpOmbOMlJxkpHH0UOgN0LpWld/t2x23Imy', 'customer', 1);

-- Customer Simulated Wallets (5000000 kobo = NGN 50,000.00; demo PIN = 1234)
INSERT INTO `wallets` (`id`, `user_id`, `account_number`, `balance_kobo`, `pin_hash`, `currency`) VALUES
    (1, 2, '2026000002', 5000000, '$2y$10$Yl1oKGmtHNaS./JIdnZBVO8t7Hc.z3UbR1BFSgg1GFq00rQq0r1Qe', 'NGN'),
    (2, 3, '2026000003', 5000000, '$2y$10$Yl1oKGmtHNaS./JIdnZBVO8t7Hc.z3UbR1BFSgg1GFq00rQq0r1Qe', 'NGN');

-- Opening Credit Ledger Entries (ensures wallet balance == sum of ledger entries)
INSERT INTO `wallet_transactions` (`wallet_id`, `user_id`, `order_id`, `reference`, `type`, `category`, `amount_kobo`, `balance_after_kobo`, `description`) VALUES
    (1, 2, NULL, 'CC-INIT-0000000002', 'credit', 'initial_credit', 5000000, 5000000, 'Initial simulated CampusCart wallet credit'),
    (2, 3, NULL, 'CC-INIT-0000000003', 'credit', 'initial_credit', 5000000, 5000000, 'Initial simulated CampusCart wallet credit');

-- Seed Audit Entry
INSERT INTO `audit_logs` (`actor_user_id`, `action`, `entity_type`, `entity_id`, `details_json`, `ip_address`) VALUES
    (1, 'database_seeded', 'system', NULL, '{"products":6,"customers":2,"admins":1}', '127.0.0.1');
