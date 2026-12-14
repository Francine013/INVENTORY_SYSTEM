-- phpMyAdmin SQL Dump
-- version 5.2.2
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1:3306
-- Generation Time: Sep 28, 2026 at 01:52 AM
-- Server version: 11.8.9-MariaDB-log
-- PHP Version: 7.2.34

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `u471803939_inventory_db`
--

-- --------------------------------------------------------

--
-- Table structure for table `activity`
--

CREATE TABLE `activity` (
  `Activity_ID` int(11) NOT NULL,
  `Activity_Type` enum('ADD PRODUCT','Stock Addition','PURCHASE ORDER','SALE','EXCHANGE','RETURN_SUPPLIER','ADJUSTMENT','RETURN','EOD','SOD','VOID','Stock Discrepancy') NOT NULL,
  `Activity_Number` varchar(50) NOT NULL,
  `is_Online` enum('Yes','No') NOT NULL DEFAULT 'No',
  `Transaction_Date` timestamp NOT NULL DEFAULT current_timestamp(),
  `Processed_By` int(11) DEFAULT NULL,
  `Approved_By` int(11) DEFAULT NULL,
  `Received_By` int(11) DEFAULT NULL,
  `Rider_Name` varchar(100) DEFAULT NULL,
  `Reference_ID` int(11) DEFAULT NULL,
  `Customer_ID` int(11) DEFAULT NULL,
  `Customer_address_ID` int(11) DEFAULT NULL,
  `Supplier_ID` int(11) DEFAULT NULL,
  `Status` varchar(50) DEFAULT NULL,
  `Is_Exchange` tinyint(4) NOT NULL DEFAULT 0,
  `Exchange_Item_ID` int(11) DEFAULT NULL,
  `Exchange_Credit` decimal(12,2) DEFAULT 0.00,
  `Exchange_Difference` decimal(12,2) NOT NULL DEFAULT 0.00,
  `Notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `activity`
--

INSERT INTO `activity` (`Activity_ID`, `Activity_Type`, `Activity_Number`, `is_Online`, `Transaction_Date`, `Processed_By`, `Approved_By`, `Received_By`, `Rider_Name`, `Reference_ID`, `Customer_ID`, `Customer_address_ID`, `Supplier_ID`, `Status`, `Is_Exchange`, `Exchange_Item_ID`, `Exchange_Credit`, `Exchange_Difference`, `Notes`) VALUES
(1, 'SOD', '090726-0001', 'No', '2026-09-07 14:53:45', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'SOD audit submitted for Sep 07, 2026. Status: APPROVED.'),
(2, 'ADD PRODUCT', '090726-0002', 'No', '2026-09-07 15:07:09', 5, NULL, NULL, NULL, NULL, NULL, NULL, 3, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADD PRODUCT via Modal] Created new product with 1 variant(s).'),
(3, 'ADD PRODUCT', '090726-0003', 'No', '2026-09-07 15:09:28', 5, NULL, NULL, NULL, NULL, NULL, NULL, 3, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADD PRODUCT via Modal] Created new product with 1 variant(s).'),
(4, 'ADD PRODUCT', '090726-0004', 'No', '2026-09-07 15:15:15', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADD PRODUCT via Modal] Created new product with 2 variant(s).'),
(5, 'ADJUSTMENT', '090726-0005', 'No', '2026-09-07 15:15:37', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[INFO UPDATE] Supplier updated via Edit Modal.'),
(6, 'ADJUSTMENT', '090726-0006', 'No', '2026-09-07 15:15:57', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[INFO UPDATE] Supplier updated via Edit Modal.'),
(7, 'ADD PRODUCT', '090726-0007', 'No', '2026-09-07 15:38:37', 5, NULL, NULL, NULL, NULL, NULL, NULL, 4, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADD PRODUCT via Modal] Created new product with 1 variant(s).'),
(8, 'EOD', '090826-0008', 'No', '2026-09-07 16:07:01', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'EOD audit submitted for Sep 07, 2026. Status: APPROVED.'),
(9, 'SOD', '090826-0009', 'No', '2026-09-07 16:07:08', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'SOD audit submitted for Sep 08, 2026. Status: APPROVED.'),
(10, 'ADD PRODUCT', '090826-0010', 'No', '2026-09-08 04:12:53', 5, NULL, NULL, NULL, NULL, NULL, NULL, 3, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADD PRODUCT via Modal] Created new product with 1 variant(s).'),
(11, 'ADJUSTMENT', '090826-0011', 'No', '2026-09-08 05:37:31', 5, NULL, NULL, NULL, NULL, NULL, NULL, 3, 'COMPLETED', 0, NULL, 0.00, 0.00, '[INFO UPDATE] Supplier updated via Edit Modal.'),
(12, 'ADJUSTMENT', '090826-0012', 'No', '2026-09-08 05:39:50', 5, NULL, NULL, NULL, NULL, NULL, NULL, 3, 'COMPLETED', 0, NULL, 0.00, 0.00, '[INFO UPDATE] Supplier updated via Edit Modal.'),
(13, 'ADJUSTMENT', '090826-0013', 'No', '2026-09-08 07:27:54', 5, NULL, NULL, NULL, NULL, NULL, NULL, 3, 'COMPLETED', 0, NULL, 0.00, 0.00, '[INFO UPDATE] Supplier updated via Edit Modal.'),
(14, 'EOD', '090926-0014', 'No', '2026-09-08 16:01:11', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'EOD audit submitted for Sep 08, 2026. Status: APPROVED.'),
(15, 'SOD', '090926-0015', 'No', '2026-09-08 16:02:00', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'SOD audit submitted for Sep 09, 2026. Status: APPROVED.'),
(16, 'ADD PRODUCT', '090926-0016', 'No', '2026-09-08 16:03:04', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADD PRODUCT via Modal] Created new product with 1 variant(s).'),
(17, 'EOD', '090926-0017', 'No', '2026-09-09 01:32:12', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'EOD audit submitted for Sep 09, 2026. Status: APPROVED.'),
(18, 'ADD PRODUCT', '090926-0018', 'No', '2026-09-09 01:38:31', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADD PRODUCT via Modal] Created new product with 1 variant(s).'),
(19, 'ADJUSTMENT', '090926-0019', 'No', '2026-09-09 15:54:53', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[INFO UPDATE] Supplier updated via Edit Modal.'),
(20, 'SOD', '091026-0020', 'No', '2026-09-09 16:10:14', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'SOD audit submitted for Sep 10, 2026. Status: APPROVED.'),
(21, 'ADD PRODUCT', '091026-0021', 'No', '2026-09-09 16:15:10', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADD PRODUCT via Modal] Created new product with 1 variant(s).'),
(22, 'ADJUSTMENT', '091026-0022', 'No', '2026-09-09 16:16:04', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[INFO UPDATE] Supplier updated via Edit Modal.'),
(23, 'ADJUSTMENT', '091026-0023', 'No', '2026-09-09 16:20:10', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[INFO UPDATE] Supplier updated via Edit Modal.'),
(24, 'ADJUSTMENT', '091026-0024', 'No', '2026-09-09 16:20:44', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[INFO UPDATE] Supplier updated via Edit Modal.'),
(25, 'ADD PRODUCT', '091026-0025', 'No', '2026-09-09 16:26:07', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADD PRODUCT via Modal] Created new product with 1 variant(s).'),
(26, 'ADJUSTMENT', '091026-0026', 'No', '2026-09-09 16:26:34', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[INFO UPDATE] Supplier updated via Edit Modal.'),
(27, 'ADJUSTMENT', '091026-0027', 'No', '2026-09-09 16:26:54', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[INFO UPDATE] Supplier updated via Edit Modal.'),
(28, 'ADJUSTMENT', '091026-0028', 'No', '2026-09-09 16:27:22', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[INFO UPDATE] Supplier updated via Edit Modal.'),
(29, 'ADD PRODUCT', '091026-0029', 'No', '2026-09-09 16:51:36', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADD PRODUCT via Modal] Created new product with 1 variant(s).'),
(30, 'ADD PRODUCT', '091026-0030', 'No', '2026-09-09 16:54:51', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADD PRODUCT via Modal] Created new product with 1 variant(s).'),
(31, 'ADD PRODUCT', '091026-0031', 'No', '2026-09-09 17:02:30', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADD PRODUCT via Modal] Created new product with 1 variant(s).'),
(32, 'Stock Addition', '091026-0032', 'No', '2026-09-09 17:07:21', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[STOCK ADDITION via Modal] Added stock for 1 variant(s).'),
(33, 'ADD PRODUCT', '091026-0033', 'No', '2026-09-09 17:11:27', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADD PRODUCT via Modal] Created new product with 1 variant(s).'),
(34, 'ADJUSTMENT', '091026-0034', 'No', '2026-09-09 17:14:52', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[INFO UPDATE] Supplier updated via Edit Modal.'),
(35, 'ADJUSTMENT', '091026-0035', 'No', '2026-09-09 17:18:09', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[INFO UPDATE] Supplier updated via Edit Modal.'),
(36, 'ADJUSTMENT', '091026-0036', 'No', '2026-09-09 17:19:22', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[INFO UPDATE] Supplier updated via Edit Modal.'),
(37, 'ADD PRODUCT', '091026-0037', 'No', '2026-09-09 17:32:56', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADD PRODUCT via Modal] Created new product with 1 variant(s).'),
(38, 'ADD PRODUCT', '091026-0038', 'No', '2026-09-09 17:48:40', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADD PRODUCT via Modal] Created new product with 2 variant(s).'),
(39, 'Stock Addition', '091026-0039', 'No', '2026-09-09 17:54:20', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[STOCK ADDITION via Modal] Added stock for 2 variant(s).'),
(40, 'ADD PRODUCT', '091026-0040', 'No', '2026-09-09 18:01:00', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADD PRODUCT via Modal] Created new product with 1 variant(s).'),
(41, 'Stock Addition', '091026-0041', 'No', '2026-09-09 18:06:09', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[STOCK ADDITION via Modal] Added stock for 2 variant(s).'),
(42, 'ADJUSTMENT', '091026-0042', 'No', '2026-09-09 18:06:25', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[INFO UPDATE] Supplier updated via Edit Modal.'),
(43, 'ADD PRODUCT', '091026-0043', 'No', '2026-09-09 18:09:24', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADD PRODUCT via Modal] Created new product with 1 variant(s).'),
(44, 'SALE', 'TRANS-20260911-0001', 'Yes', '2026-09-10 17:55:52', 8, 8, NULL, NULL, 1, 19, 17, NULL, 'Preparing Order', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(45, 'EOD', '091126-0044', 'No', '2026-09-10 17:54:44', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'EOD audit submitted for Sep 10, 2026. Status: APPROVED.'),
(46, 'SOD', '091126-0045', 'No', '2026-09-10 17:54:51', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'SOD audit submitted for Sep 11, 2026. Status: APPROVED.'),
(47, 'SALE', '091126-0046', 'No', '2026-09-10 17:56:20', 8, NULL, 0, NULL, 2, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, NULL),
(48, 'ADJUSTMENT', '091126-0047', 'No', '2026-09-10 17:58:19', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADJUSTMENT – REMOVE] Prev: 9 → New: 8. Note: [Supplier Defect] Damaged Product Note: [SUPPLIER_DEFECT] damage from Damage Activity Number 091126-0047'),
(49, 'EOD', '091226-0048', 'No', '2026-09-12 03:16:39', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'EOD audit submitted for Sep 11, 2026. Status: APPROVED.'),
(50, 'SOD', '091226-0049', 'No', '2026-09-12 03:18:21', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'SOD audit submitted for Sep 12, 2026. Status: APPROVED.'),
(51, 'SALE', 'TRANS-20260912-0003', 'Yes', '2026-09-12 03:25:20', 8, 8, 8, NULL, 2, 19, 17, NULL, 'Completed', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(52, 'RETURN_SUPPLIER', '091226-0050', 'No', '2026-09-12 03:30:51', 1, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[RTV REJECTED – Stock Restored] RTV #1. Stock returned to inventory.'),
(53, 'SALE', 'TRANS-20260914-0004', 'Yes', '2026-09-13 16:04:44', NULL, NULL, NULL, NULL, 3, 19, 17, NULL, 'Payment Verification', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(54, 'EOD', '091426-0051', 'No', '2026-09-13 16:06:33', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'EOD audit submitted for Sep 12, 2026. Status: APPROVED.'),
(55, 'SOD', '091426-0052', 'No', '2026-09-13 16:07:19', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'SOD audit submitted for Sep 14, 2026. Status: APPROVED.'),
(56, 'SALE', 'TRANS-20260914-0005', 'Yes', '2026-09-14 02:16:07', NULL, NULL, NULL, NULL, 4, 20, 18, NULL, 'Payment Verification', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(59, 'SALE', 'TRANS-20260914-0006', 'Yes', '2026-09-14 04:31:58', NULL, NULL, NULL, NULL, 5, 21, 19, NULL, 'Payment Verification', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(60, 'ADJUSTMENT', '091426-0053', 'No', '2026-09-14 06:07:36', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[INFO UPDATE] Supplier updated via Edit Modal.'),
(61, 'ADD PRODUCT', '091426-0054', 'No', '2026-09-14 06:12:08', 5, NULL, NULL, NULL, NULL, NULL, NULL, 5, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADD PRODUCT via Modal] Created new product with 1 variant(s).'),
(62, 'ADD PRODUCT', '091426-0055', 'No', '2026-09-14 06:15:32', 5, NULL, NULL, NULL, NULL, NULL, NULL, 4, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADD PRODUCT via Modal] Created new product with 1 variant(s).'),
(63, 'ADJUSTMENT', '091426-0056', 'No', '2026-09-14 06:21:41', 9, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADJUSTMENT – REMOVE] Prev: 3 → New: 1. Note: [Store Damage] Damaged Product Note: [STORE_DAMAGE] Damaged Item from Damage Activity Number 091426-0056'),
(64, 'SALE', 'TRANS-20260914-0007', 'Yes', '2026-09-14 06:26:17', NULL, NULL, NULL, NULL, 6, 19, 17, NULL, 'Payment Verification', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(65, 'SALE', 'TRANS-20260914-0008', 'Yes', '2026-09-14 13:58:15', 8, 8, 8, NULL, 7, 23, 21, NULL, 'Delivered', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(66, 'SALE', 'TRANS-20260914-0009', 'Yes', '2026-09-14 06:50:29', 8, 8, 8, NULL, 8, 25, 22, NULL, 'Completed', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(67, 'SALE', 'TRANS-20260914-0010', 'Yes', '2026-09-14 14:21:53', 8, NULL, NULL, NULL, 9, 25, 22, NULL, 'CANCELLED', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(68, 'SALE', 'TRANS-20260914-0011', 'Yes', '2026-09-14 14:20:51', 8, NULL, NULL, NULL, 10, 27, 25, NULL, 'CANCELLED', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(69, 'SALE', 'TRANS-20260914-0012', 'Yes', '2026-09-14 07:15:32', 8, 8, NULL, NULL, 11, 29, 26, NULL, 'Preparing Order', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(70, 'SALE', 'TRANS-20260914-0013', 'Yes', '2026-09-14 07:32:15', 8, 8, 8, NULL, 12, 31, 28, NULL, 'Delivered', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(71, 'SALE', 'TRANS-20260914-0014', 'Yes', '2026-09-14 07:32:11', 8, 8, 8, NULL, 13, 30, 27, NULL, 'Delivered', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(72, 'SALE', 'TRANS-20260914-0015', 'Yes', '2026-09-14 07:53:43', 8, 8, NULL, NULL, 14, 33, 29, NULL, 'Preparing Order', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(73, 'SALE', 'TRANS-20260914-0016', 'Yes', '2026-09-14 07:56:18', 8, 8, NULL, NULL, 15, 34, 30, NULL, 'Preparing to Ship', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(74, 'SALE', 'TRANS-20260914-0017', 'Yes', '2026-09-14 13:37:52', 8, NULL, NULL, NULL, 16, 35, 31, NULL, 'CANCELLED', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(75, 'SALE', 'TRANS-20260914-0018', 'Yes', '2026-09-14 08:22:42', 8, 8, NULL, NULL, 17, 36, 32, NULL, 'Preparing to Ship', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(76, 'SALE', 'TRANS-20260914-0019', 'Yes', '2026-09-14 08:27:01', 8, 8, NULL, NULL, 18, 37, 33, NULL, 'Preparing Order', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(77, 'SALE', 'TRANS-20260914-0020', 'Yes', '2026-09-14 09:07:43', 8, 8, 8, NULL, 19, 38, 34, NULL, 'Delivered', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(78, 'SALE', 'TRANS-20260914-0021', 'Yes', '2026-09-14 09:06:55', 8, 8, 8, NULL, 20, 39, 35, NULL, 'Delivered', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(79, 'SALE', 'TRANS-20260914-0022', 'Yes', '2026-09-14 14:24:20', 8, 8, NULL, NULL, 21, 41, 36, NULL, 'Preparing Order', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(80, 'SALE', 'TRANS-20260914-0023', 'Yes', '2026-09-14 14:40:18', 8, NULL, NULL, NULL, 22, 19, 17, NULL, 'CANCELLED', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(81, 'PURCHASE ORDER', '091426-0057', 'No', '2026-09-14 14:41:45', 5, 1, 5, 'Jean Dela Cruz', 1, NULL, NULL, 4, 'COMPLETED', 0, NULL, 0.00, 0.00, 'PO Request: PO-20260914-0001\n[2026-09-14 22:42] Received 10, Returned 0. Rider: Jean Dela Cruz.'),
(82, 'SALE', 'TRANS-20260914-0024', 'Yes', '2026-09-14 15:02:04', 8, 8, NULL, NULL, 23, 42, 37, NULL, 'Preparing Order', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(83, 'SALE', 'TRANS-20260915-0025', 'Yes', '2026-09-14 16:04:11', NULL, NULL, NULL, NULL, 24, 19, 17, NULL, 'Payment Verification', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(84, 'EOD', '091526-0058', 'No', '2026-09-14 16:05:23', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'EOD audit submitted for Sep 14, 2026. Status: APPROVED.'),
(85, 'SOD', '091526-0059', 'No', '2026-09-14 16:05:29', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'SOD audit submitted for Sep 15, 2026. Status: APPROVED.'),
(86, 'SALE', 'TRANS-20260915-0026', 'Yes', '2026-09-14 16:16:17', 8, 8, NULL, NULL, 25, 19, 17, NULL, 'Preparing Order', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(87, 'SALE', 'TRANS-20260915-0027', 'Yes', '2026-09-27 18:10:55', 8, 8, NULL, NULL, 26, 19, 17, NULL, 'Payment Verified', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(88, 'SALE', 'TRANS-20260915-0028', 'Yes', '2026-09-14 16:23:05', NULL, NULL, NULL, NULL, 27, 22, 20, NULL, 'Payment Verification', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(89, 'SALE', 'TRANS-20260915-0029', 'Yes', '2026-09-27 12:10:22', 8, 8, NULL, NULL, 28, 16, 14, NULL, 'Out for Delivery', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(90, 'SALE', 'TRANS-20260915-0030', 'Yes', '2026-09-14 16:55:02', NULL, NULL, NULL, NULL, 29, 19, 17, NULL, 'Payment Verification', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(91, 'SALE', 'TRANS-20260915-0031', 'Yes', '2026-09-14 16:57:48', NULL, NULL, NULL, NULL, 30, 22, 20, NULL, 'Payment Verification', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(92, 'SALE', 'TRANS-20260915-0032', 'Yes', '2026-09-14 17:04:43', NULL, NULL, NULL, NULL, 31, 19, 17, NULL, 'Payment Verification', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(93, 'ADJUSTMENT', '091526-0060', 'No', '2026-09-14 17:07:37', 5, NULL, NULL, NULL, NULL, NULL, NULL, 3, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADJUSTMENT – REMOVE] Prev: 10 → New: 9. Note: [Store Damage] Damaged Product Note: [STORE_DAMAGE] Torn Sole from Damage Activity Number 091526-0060'),
(94, 'ADJUSTMENT', '091526-0061', 'No', '2026-09-14 17:11:19', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADJUSTMENT – REMOVE] Prev: 8 → New: 7. Note: [Store Damage] Damaged Product Note: [STORE_DAMAGE] Damage po nabasa from Damage Activity Number 091526-0061'),
(95, 'ADJUSTMENT', '091526-0062', 'No', '2026-09-14 17:17:10', 5, NULL, NULL, NULL, NULL, NULL, NULL, 4, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADJUSTMENT – REMOVE] Prev: 10 → New: 9. Note: [Store Damage] Damaged Product Note: [STORE_DAMAGE] Torn Sole from Damage Activity Number 091526-0062'),
(96, 'ADJUSTMENT', '091526-0063', 'No', '2026-09-14 23:08:06', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADJUSTMENT – REMOVE] Prev: 7 → New: 6. Note: [Supplier Defect] Damaged Product Note: [SUPPLIER_DEFECT] damaged from Damage Activity Number 091526-0063'),
(97, 'RETURN', '091526-0064', 'No', '2026-09-14 23:11:47', 8, NULL, 0, NULL, 2, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'Customer return. RTV-3 created (PENDING). Customer Return (Defective) from Sale #TRANS-20260911-0002. Reason: damage'),
(98, 'EXCHANGE', '091526-0065', 'No', '2026-09-14 23:12:06', 8, NULL, 0, NULL, 2, NULL, NULL, NULL, 'COMPLETED', 1, 3, 1500.00, -1000.00, '{\"exchange_credit\":1500,\"exchange_difference\":-1000,\"payment_method\":\"CASH\",\"amount_paid\":0,\"change_amount\":0,\"reference_number\":\"\",\"customer_id\":null,\"customer_name\":\"Walk-in\",\"customer_address\":\"\",\"customer_contact\":\"\"}'),
(99, 'SALE', '091526-0066', 'No', '2026-09-14 23:15:22', 8, NULL, 0, NULL, 33, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, NULL),
(100, 'RETURN', '091526-0067', 'No', '2026-09-14 23:15:51', 8, NULL, 0, NULL, 33, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'Customer return. RTV-4 created (PENDING). Customer Return (Defective) from Sale #TRANS-20260915-0033. Reason: damage'),
(101, 'EXCHANGE', '091526-0068', 'No', '2026-09-14 23:16:09', 8, NULL, 0, NULL, 33, NULL, NULL, NULL, 'COMPLETED', 1, 44, 9000.00, -5000.00, '{\"exchange_credit\":9000,\"exchange_difference\":-5000,\"payment_method\":\"CASH\",\"amount_paid\":0,\"change_amount\":0,\"reference_number\":\"\",\"customer_id\":null,\"customer_name\":\"Walk-in\",\"customer_address\":\"\",\"customer_contact\":\"\"}'),
(102, 'SALE', 'TRANS-20260915-0034', 'Yes', '2026-09-15 02:15:36', NULL, NULL, NULL, NULL, 32, 44, 41, NULL, 'Payment Verification', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(103, 'SALE', 'TRANS-20260915-0035', 'Yes', '2026-09-15 02:29:51', NULL, NULL, NULL, NULL, 33, 44, 41, NULL, 'Payment Verification', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(104, 'SALE', 'TRANS-20260915-0036', 'Yes', '2026-09-15 02:47:27', 8, 8, NULL, NULL, 34, 19, 17, NULL, 'Preparing to Ship', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(105, 'EOD', '091526-0069', 'No', '2026-09-15 02:38:42', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'EOD audit submitted for Sep 15, 2026. Status: APPROVED.'),
(106, 'SALE', 'TRANS-20260915-0037', 'Yes', '2026-09-15 05:25:19', 8, NULL, NULL, NULL, 35, 46, 42, NULL, 'Re-upload Proof of Payment', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(107, 'SALE', '091526-0070', 'No', '2026-09-15 05:53:26', 8, NULL, 0, NULL, 38, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, NULL),
(108, 'SALE', 'TRANS-20260915-0039', 'Yes', '2026-09-27 12:07:03', 8, 8, NULL, NULL, 36, 46, 42, NULL, 'Preparing to Ship', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(109, 'SALE', 'TRANS-20260915-0040', 'Yes', '2026-09-15 07:43:50', 8, 8, NULL, NULL, 37, 16, 14, NULL, 'Preparing Order', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(110, 'SALE', 'TRANS-20260915-0041', 'Yes', '2026-09-18 15:11:42', 8, 8, 8, NULL, 38, 16, 14, NULL, 'Delivery Confirmation Pending', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(111, 'ADD PRODUCT', '091526-0071', 'No', '2026-09-15 09:09:14', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADD PRODUCT via Modal] Created new product with 1 variant(s).'),
(112, 'SALE', '091526-0072', 'No', '2026-09-15 09:51:16', 8, NULL, 0, NULL, 42, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, NULL),
(113, 'SALE', 'TRANS-20260916-0043', 'Yes', '2026-09-26 10:03:14', 8, 8, NULL, NULL, 39, 48, 43, NULL, 'Preparing to Ship', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(114, 'SOD', '091626-0073', 'No', '2026-09-16 02:03:19', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'SOD audit submitted for Sep 16, 2026. Status: APPROVED.'),
(115, 'SALE', 'TRANS-20260916-0044', 'Yes', '2026-09-16 03:21:45', 8, 8, NULL, NULL, 40, 19, 17, NULL, 'Preparing Order', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(116, 'EOD', '091826-0074', 'No', '2026-09-18 08:29:03', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'EOD audit submitted for Sep 16, 2026. Status: APPROVED.'),
(117, 'SOD', '091826-0075', 'No', '2026-09-18 08:29:09', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'SOD audit submitted for Sep 18, 2026. Status: APPROVED.'),
(118, 'SALE', 'TRANS-20260918-0045', 'Yes', '2026-09-26 09:55:22', 8, 8, NULL, NULL, 41, 19, 17, NULL, 'Preparing to Ship', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(119, 'SALE', 'TRANS-20260918-0046', 'Yes', '2026-09-26 08:21:18', 8, 8, NULL, NULL, 42, 19, 17, NULL, 'Preparing to Ship', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(120, 'SALE', 'TRANS-20260919-0047', 'Yes', '2026-09-27 11:51:12', 8, 8, NULL, NULL, 43, 22, 20, NULL, 'Rider Assigned', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(121, 'SALE', 'TRANS-20260919-0048', 'Yes', '2026-09-26 10:04:23', 8, 8, NULL, NULL, 44, 55, 45, NULL, 'Preparing to Ship', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(122, 'SALE', 'TRANS-20260919-0049', 'Yes', '2026-09-26 07:48:21', 8, 8, NULL, NULL, 45, 54, 47, NULL, 'Preparing Order', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(123, 'SALE', 'TRANS-20260919-0050', 'Yes', '2026-09-26 07:54:56', 8, 8, NULL, NULL, 46, 16, 14, NULL, 'Preparing Order', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(124, 'SALE', 'TRANS-20260919-0051', 'Yes', '2026-09-26 02:11:52', 8, 8, NULL, NULL, 47, 54, 47, NULL, 'Preparing Order', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(125, 'EOD', '091926-0076', 'No', '2026-09-19 09:21:31', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'EOD audit submitted for Sep 18, 2026. Status: APPROVED.'),
(126, 'SOD', '091926-0077', 'No', '2026-09-19 09:21:51', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'SOD audit submitted for Sep 19, 2026. Status: APPROVED.'),
(127, 'SALE', 'TRANS-20260919-0052', 'Yes', '2026-09-21 16:15:48', 8, 8, NULL, NULL, 48, 19, 44, NULL, 'Preparing Order', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(128, 'SALE', 'TRANS-20260919-0053', 'Yes', '2026-09-26 07:47:06', 8, 8, NULL, NULL, 49, 19, 44, NULL, 'Preparing Order', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(129, 'SALE', 'TRANS-20260919-0054', 'Yes', '2026-09-21 15:38:40', 8, 8, NULL, NULL, 50, 57, 48, NULL, 'Preparing Order', 0, NULL, 0.00, 0.00, 'Customer placed an online order.'),
(130, 'EOD', '092126-0078', 'No', '2026-09-21 07:53:17', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'EOD audit submitted for Sep 19, 2026. Status: APPROVED.'),
(131, 'SOD', '092126-0079', 'No', '2026-09-21 07:53:25', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'SOD audit submitted for Sep 21, 2026. Status: APPROVED.'),
(132, 'EOD', '092226-0080', 'No', '2026-09-21 16:04:09', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'EOD audit submitted for Sep 21, 2026. Status: APPROVED.'),
(133, 'SOD', '092226-0081', 'No', '2026-09-21 16:04:16', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'SOD audit submitted for Sep 22, 2026. Status: APPROVED.'),
(134, 'EOD', '092326-0082', 'No', '2026-09-22 16:36:19', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'EOD audit submitted for Sep 22, 2026. Status: APPROVED.'),
(135, 'SOD', '092326-0083', 'No', '2026-09-22 16:36:28', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'SOD audit submitted for Sep 23, 2026. Status: APPROVED.'),
(136, 'SALE', '092326-0084', 'No', '2026-09-23 03:40:31', 8, NULL, 0, NULL, 55, 19, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, NULL),
(137, 'SALE', '092326-0085', 'No', '2026-09-23 03:41:13', 8, NULL, 0, NULL, 56, 19, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, NULL),
(138, 'SALE', '092326-0086', 'No', '2026-09-23 03:45:35', 8, NULL, 0, NULL, 57, 19, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, NULL),
(139, 'EOD', '092626-0087', 'No', '2026-09-26 02:08:42', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'EOD audit submitted for Sep 23, 2026. Status: APPROVED.'),
(140, 'SOD', '092626-0088', 'No', '2026-09-26 02:08:48', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'SOD audit submitted for Sep 26, 2026. Status: APPROVED.'),
(141, 'PURCHASE ORDER', '092626-0089', 'No', '2026-09-26 11:29:57', 5, 1, 5, 'Jhiro Dela Cruz', 2, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, 'PO Request: PO-20260926-0001\n[2026-09-27 09:31] Received 10, Returned 0. Rider: Jhiro Dela Cruz.'),
(142, 'EOD', '092726-0090', 'No', '2026-09-26 17:49:42', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'EOD audit submitted for Sep 26, 2026. Status: APPROVED.'),
(143, 'SOD', '092726-0091', 'No', '2026-09-26 17:49:47', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'SOD audit submitted for Sep 27, 2026. Status: APPROVED.'),
(144, 'ADJUSTMENT', '092726-0092', 'No', '2026-09-26 17:53:18', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[INFO UPDATE] Supplier updated via Edit Modal.'),
(145, 'ADJUSTMENT', '092726-0093', 'No', '2026-09-26 17:53:36', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[INFO UPDATE] Supplier updated via Edit Modal.'),
(146, 'PURCHASE ORDER', '092726-0094', 'No', '2026-09-26 17:56:36', 5, 1, 5, 'Jhiro Dela Cruz', 3, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, 'PO Request: PO-20260927-0001\n[2026-09-27 02:02] Received 10, Returned 0. Rider: Jhiro Dela Cruz.'),
(147, 'PURCHASE ORDER', '092726-0095', 'No', '2026-09-27 01:33:02', 5, 1, 5, 'Jhiro Dela Cruz', 4, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, 'PO Request: PO-20260927-0002\n[2026-09-27 09:36] Received 10, Returned 0. Rider: Jhiro Dela Cruz.'),
(148, 'PURCHASE ORDER', '092726-0096', 'No', '2026-09-27 01:46:48', 5, 1, 5, 'Jhiro Holland', 6, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, 'PO Request: PO-20260927-0003\n[2026-09-27 15:16] Nike Air Jordan 4, 10 US / Metallic Red, SKU NIK-AIJO-10-MERE-0002, barcode 1010100102010101010010 — Received 10, Returned 0. Rider: Jhiro Holland.\n=== RECEIPT DETAIL ===\nPO: PO-20260927-0003\nReceived by: Jhiro Holland\nReturn reason: wrong item\nVariants in this receipt: 3\n--- Variant 1 of 3 ---\n  Item: Nike Air Jordan 4, 10 US / Metallic Red, SKU NIK-AIJO-10-MERE-0002, barcode 1010100102010101010010\n  Ordered: 10 | Received: 10 | Returned: 0\n  Cost price: PHP 1,500.00 | Selling price: PHP 2,000.00\n--- Variant 2 of 3 ---\n  Item: Nike Jordan Hydro 11, 9 US / Silver, SKU NIK-JOHY-9-SILV-0011, barcode 35173691491\n  Ordered: 10 | Received: 8 | Returned: 2\n  Cost price: PHP 1,200.00 | Selling price: PHP 1,800.00\n--- Variant 3 of 3 ---\n  Item: Nike Jordan Hydro 4, 9 US / Industrial Blue, SKU NIK-JOHY-9-INBL-0010, barcode 89907352631\n  Ordered: 10 | Received: 0 | Returned: 10\n  Cost price: PHP 1,200.00 | Selling price: PHP 1,500.00'),
(149, 'PURCHASE ORDER', '092726-0097', 'No', '2026-09-27 07:16:58', 5, NULL, 5, 'Jhiro Holland', 7, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'PO receive started.\n[2026-09-27 15:16] Nike Jordan Hydro 11, 9 US / Silver, SKU NIK-JOHY-9-SILV-0011, barcode 35173691491 — Received 8, Returned 2. Rider: Jhiro Holland.'),
(150, 'ADJUSTMENT', '092726-0098', 'No', '2026-09-27 09:00:11', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADJUSTMENT – REMOVE] Prev: 9 → New: 8. Note: [Supplier Defect] Damaged Product Note: [SUPPLIER_DEFECT] staff from Damage Activity Number 092726-0098'),
(151, 'ADJUSTMENT', '092726-0099', 'No', '2026-09-27 09:18:59', 5, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'COMPLETED', 0, NULL, 0.00, 0.00, '[ADJUSTMENT – REMOVE] Prev: 10 → New: 9. Note: [Store Damage] Damaged Product Note: damage po from Damage Activity Number 092726-0099'),
(152, 'SALE', '092726-0100', 'No', '2026-09-27 11:09:34', 8, NULL, 0, NULL, 58, 17, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, NULL),
(153, 'SALE', '092726-0101', 'No', '2026-09-27 11:23:01', 8, NULL, 0, NULL, 59, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, NULL),
(154, 'SALE', '092726-0102', 'No', '2026-09-27 11:25:40', 8, NULL, 0, NULL, 60, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, NULL),
(155, 'SALE', '092726-0103', 'No', '2026-09-27 11:55:24', 8, NULL, 0, NULL, 61, 16, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, NULL),
(156, 'SALE', '092726-0104', 'No', '2026-09-27 12:06:48', 8, NULL, 0, NULL, 62, 17, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, NULL),
(157, 'EOD', '092826-0105', 'No', '2026-09-27 18:03:26', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'EOD audit submitted for Sep 27, 2026. Status: APPROVED.'),
(158, 'SOD', '092826-0106', 'No', '2026-09-27 18:03:35', 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, 'SOD audit submitted for Sep 28, 2026. Status: APPROVED.'),
(159, 'SALE', '092826-0107', 'No', '2026-09-27 18:09:56', 8, NULL, 0, NULL, 63, NULL, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, NULL),
(160, 'SALE', '092826-0108', 'No', '2026-09-27 20:11:52', 8, NULL, 0, NULL, 64, 19, NULL, NULL, 'COMPLETED', 0, NULL, 0.00, 0.00, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `activity_details`
--

CREATE TABLE `activity_details` (
  `Detail_ID` int(11) NOT NULL,
  `Activity_ID` int(11) DEFAULT 0,
  `rtv_ID` int(11) NOT NULL DEFAULT 0,
  `Variant_ID` int(11) NOT NULL,
  `Quantity` int(11) NOT NULL,
  `Previous_Stock` int(11) NOT NULL,
  `New_Stock` int(11) NOT NULL,
  `Unit_Price` decimal(10,2) NOT NULL,
  `Subtotal` decimal(12,2) GENERATED ALWAYS AS (abs(`Quantity`) * `Unit_Price`) STORED
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `activity_details`
--

INSERT INTO `activity_details` (`Detail_ID`, `Activity_ID`, `rtv_ID`, `Variant_ID`, `Quantity`, `Previous_Stock`, `New_Stock`, `Unit_Price`) VALUES
(1, 1, 0, 41, 2, 13, 11, 3000.00),
(2, 1, 0, 13, 1, 4, 3, 0.00),
(3, 2, 0, 44, 1, 4, 3, 3750.00),
(4, 2, 0, 13, 1, 3, 2, 0.00),
(5, 4, 0, 30, 1, 4, 3, 675.00),
(6, 5, 0, 41, 2, 15, 13, 3000.00),
(7, 5, 0, 13, 1, 4, 3, 0.00),
(8, 6, 0, 41, 1, 13, 12, 3000.00),
(9, 6, 0, 13, 1, 3, 2, 0.00),
(10, 2, 0, 1, 3, 0, 3, 0.00),
(11, 3, 0, 2, 3, 0, 3, 0.00),
(12, 4, 0, 3, 3, 0, 3, 0.00),
(13, 4, 0, 4, 3, 0, 3, 0.00),
(14, 5, 0, 4, 0, 3, 3, 0.00),
(15, 6, 0, 4, 0, 3, 3, 0.00),
(16, 7, 0, 5, 3, 0, 3, 0.00),
(17, 10, 0, 6, 10, 0, 10, 0.00),
(18, 11, 0, 6, 0, 10, 10, 0.00),
(19, 12, 0, 6, 0, 10, 10, 0.00),
(20, 13, 0, 6, 0, 10, 10, 0.00),
(21, 16, 0, 7, 10, 0, 10, 0.00),
(22, 18, 0, 8, 10, 0, 10, 0.00),
(23, 19, 0, 7, 0, 10, 10, 0.00),
(24, 21, 0, 9, 10, 0, 10, 0.00),
(25, 22, 0, 9, 0, 10, 10, 0.00),
(26, 23, 0, 9, 0, 10, 10, 0.00),
(27, 24, 0, 9, 0, 10, 10, 0.00),
(28, 25, 0, 10, 10, 0, 10, 0.00),
(29, 26, 0, 10, 0, 10, 10, 0.00),
(30, 27, 0, 10, 0, 10, 10, 0.00),
(31, 28, 0, 10, 0, 10, 10, 0.00),
(32, 29, 0, 11, 10, 0, 10, 0.00),
(33, 30, 0, 12, 10, 0, 10, 0.00),
(34, 31, 0, 13, 10, 0, 10, 0.00),
(35, 32, 0, 13, 10, 10, 20, 0.00),
(36, 33, 0, 14, 10, 0, 10, 0.00),
(37, 34, 0, 10, 0, 10, 10, 0.00),
(38, 35, 0, 12, 0, 10, 10, 0.00),
(39, 36, 0, 11, 0, 10, 10, 0.00),
(40, 37, 0, 15, 10, 0, 10, 0.00),
(41, 38, 0, 16, 10, 0, 10, 0.00),
(42, 38, 0, 17, 10, 0, 10, 0.00),
(43, 39, 0, 13, 1, 20, 21, 0.00),
(44, 39, 0, 18, 10, 0, 10, 0.00),
(45, 40, 0, 19, 10, 0, 10, 0.00),
(46, 41, 0, 9, 1, 10, 11, 0.00),
(47, 41, 0, 20, 10, 0, 10, 0.00),
(48, 42, 0, 19, 0, 10, 10, 0.00),
(49, 43, 0, 21, 10, 0, 10, 0.00),
(50, 44, 0, 21, 1, 10, 9, 3800.00),
(51, 44, 0, 7, 1, 10, 9, 0.00),
(52, 47, 0, 8, 1, 10, 9, 1500.00),
(53, 47, 0, 7, 1, 9, 8, 0.00),
(54, 48, 1, 8, -1, 9, 8, 0.00),
(55, 51, 0, 19, 1, 10, 9, 4600.00),
(56, 51, 0, 7, 1, 8, 7, 0.00),
(57, 52, 0, 8, 1, 8, 9, 0.00),
(58, 53, 0, 21, 1, 9, 8, 3800.00),
(59, 53, 0, 7, 1, 7, 6, 0.00),
(60, 56, 0, 19, 1, 9, 8, 4600.00),
(61, 56, 0, 7, 1, 6, 5, 0.00),
(62, 59, 0, 19, 1, 8, 7, 4600.00),
(63, 59, 0, 7, 1, 5, 4, 0.00),
(64, 60, 0, 15, 0, 10, 10, 0.00),
(65, 61, 0, 22, 10, 0, 10, 0.00),
(66, 62, 0, 23, 12, 0, 12, 0.00),
(67, 63, 0, 3, -2, 3, 1, 0.00),
(68, 64, 0, 3, 1, 1, 0, 2000.00),
(69, 64, 0, 7, 1, 4, 3, 0.00),
(70, 65, 0, 21, 1, 8, 7, 3800.00),
(71, 65, 0, 8, 2, 9, 7, 1500.00),
(72, 65, 0, 7, 3, 3, 0, 0.00),
(73, 66, 0, 23, 1, 12, 11, 4795.00),
(74, 67, 0, 23, 11, 11, 0, 4795.00),
(75, 68, 0, 21, 1, 7, 6, 3800.00),
(76, 69, 0, 19, 1, 7, 6, 4600.00),
(77, 70, 0, 21, 2, 6, 4, 3800.00),
(78, 71, 0, 21, 2, 4, 2, 3800.00),
(79, 72, 0, 22, 2, 10, 8, 4295.00),
(80, 73, 0, 22, 1, 8, 7, 4295.00),
(81, 74, 0, 14, 1, 10, 9, 2600.00),
(82, 75, 0, 22, 1, 7, 6, 4295.00),
(83, 76, 0, 19, 1, 6, 5, 4600.00),
(84, 76, 0, 22, 1, 6, 5, 4295.00),
(85, 77, 0, 14, 1, 9, 8, 2600.00),
(86, 78, 0, 22, 1, 5, 4, 4295.00),
(87, 79, 0, 2, 1, 3, 2, 2000.00),
(88, 80, 0, 23, 2, 11, 9, 4795.00),
(89, 81, 0, 3, 10, 0, 0, 1500.00),
(90, 81, 0, 3, 10, 0, 10, 1500.00),
(91, 82, 0, 21, 1, 3, 2, 3800.00),
(92, 83, 0, 23, 1, 11, 10, 4795.00),
(93, 86, 0, 23, 1, 10, 9, 4795.00),
(94, 86, 0, 15, 2, 10, 8, 3600.00),
(95, 87, 0, 8, 2, 7, 5, 1500.00),
(96, 88, 0, 8, 2, 5, 3, 1500.00),
(97, 89, 0, 21, 1, 2, 1, 3800.00),
(98, 90, 0, 8, 1, 3, 2, 1500.00),
(99, 91, 0, 8, 2, 2, 0, 1500.00),
(100, 92, 0, 13, 2, 22, 20, 3000.00),
(101, 93, 0, 6, -1, 10, 9, 0.00),
(102, 94, 0, 15, -1, 8, 7, 0.00),
(103, 95, 0, 3, -1, 10, 9, 0.00),
(104, 96, 2, 15, -1, 7, 6, 0.00),
(105, 97, 0, 8, 1, 0, 0, 1500.00),
(106, 98, 0, 1, 1, 3, 2, 500.00),
(107, 99, 0, 13, 3, 21, 18, 3000.00),
(108, 100, 0, 13, 3, 18, 18, 3000.00),
(109, 101, 0, 2, 2, 2, 0, 2000.00),
(110, 102, 0, 15, 2, 6, 4, 3600.00),
(111, 103, 0, 23, 1, 9, 8, 4795.00),
(112, 103, 0, 21, 1, 1, 0, 3800.00),
(113, 104, 0, 23, 1, 8, 7, 4795.00),
(114, 106, 0, 19, 1, 5, 4, 4600.00),
(115, 107, 0, 12, 1, 10, 9, 1800.00),
(116, 108, 0, 17, 1, 10, 9, 4500.00),
(117, 109, 0, 23, 1, 7, 6, 4795.00),
(118, 110, 0, 19, 1, 4, 3, 4600.00),
(119, 111, 0, 24, 10, 0, 10, 0.00),
(120, 112, 0, 24, 1, 10, 9, 3600.00),
(121, 113, 0, 14, 1, 9, 8, 2600.00),
(122, 113, 0, 19, 1, 3, 2, 4600.00),
(123, 115, 0, 22, 1, 4, 3, 4295.00),
(124, 118, 0, 23, 1, 6, 5, 4795.00),
(125, 0, 5, 6, 4, 9, 5, 2000.00),
(126, 119, 0, 23, 5, 5, 0, 4795.00),
(127, 120, 0, 13, 1, 18, 17, 3000.00),
(128, 121, 0, 22, 3, 3, 0, 4295.00),
(129, 122, 0, 12, 9, 9, 0, 1800.00),
(130, 122, 0, 11, 10, 10, 0, 1500.00),
(131, 122, 0, 24, 9, 9, 0, 3600.00),
(132, 122, 0, 19, 2, 2, 0, 4600.00),
(133, 123, 0, 15, 1, 4, 3, 3600.00),
(134, 124, 0, 15, 3, 3, 0, 3600.00),
(135, 124, 0, 16, 1, 10, 9, 4500.00),
(136, 124, 0, 17, 1, 9, 8, 4500.00),
(137, 127, 0, 10, 1, 10, 9, 2700.00),
(138, 128, 0, 13, 1, 17, 16, 3000.00),
(139, 129, 0, 13, 1, 16, 15, 3000.00),
(140, 136, 0, 6, 1, 5, 4, 2500.00),
(141, 137, 0, 6, 1, 4, 3, 2500.00),
(142, 138, 0, 6, 1, 3, 2, 2500.00),
(143, 141, 0, 7, 10, 0, 0, 15.00),
(144, 144, 0, 7, 0, 0, 0, 0.00),
(145, 145, 0, 7, 0, 0, 0, 0.00),
(146, 146, 0, 6, 10, 2, 2, 2000.00),
(147, 146, 0, 6, 10, 2, 12, 2000.00),
(148, 141, 0, 7, 10, 0, 10, 15.00),
(149, 147, 0, 15, 10, 0, 0, 3300.00),
(150, 147, 0, 24, 10, 0, 0, 3300.00),
(151, 147, 0, 15, 10, 0, 10, 3300.00),
(152, 148, 0, 2, 10, 0, 0, 1500.00),
(153, 148, 0, 12, 10, 0, 0, 1200.00),
(154, 148, 0, 11, 10, 0, 0, 1200.00),
(155, 0, 6, 15, 1, 10, 9, 3300.00),
(156, 148, 0, 2, 10, 0, 10, 1500.00),
(157, 149, 0, 12, 8, 0, 8, 1200.00),
(158, 150, 9, 15, -1, 9, 8, 0.00),
(159, 151, 0, 7, -1, 10, 9, 0.00),
(160, 152, 0, 6, 1, 12, 11, 3500.00),
(161, 152, 0, 7, 1, 9, 8, 0.00),
(162, 153, 0, 6, 1, 11, 10, 3500.00),
(163, 153, 0, 7, 1, 8, 7, 0.00),
(164, 154, 0, 6, 1, 10, 9, 3500.00),
(165, 154, 0, 7, 1, 7, 6, 0.00),
(166, 155, 0, 13, 1, 15, 14, 3000.00),
(167, 155, 0, 7, 1, 6, 5, 0.00),
(168, 156, 0, 2, 1, 10, 9, 2000.00),
(169, 156, 0, 7, 1, 5, 4, 0.00),
(170, 159, 0, 15, 1, 8, 7, 5600.00),
(171, 159, 0, 7, 1, 4, 3, 0.00),
(172, 160, 0, 15, 1, 7, 6, 5600.00),
(173, 160, 0, 7, 1, 3, 2, 0.00);

-- --------------------------------------------------------

--
-- Table structure for table `audit_details`
--

CREATE TABLE `audit_details` (
  `Detail_ID` int(11) NOT NULL,
  `Audit_ID` int(11) NOT NULL,
  `Variant_ID` int(11) NOT NULL,
  `Expected_Qty` int(11) NOT NULL,
  `Counted_Qty` int(11) NOT NULL,
  `Variance` int(11) NOT NULL,
  `Reason` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `audit_details`
--

INSERT INTO `audit_details` (`Detail_ID`, `Audit_ID`, `Variant_ID`, `Expected_Qty`, `Counted_Qty`, `Variance`, `Reason`) VALUES
(1, 2, 3, 3, 3, 0, NULL),
(2, 2, 4, 3, 3, 0, NULL),
(3, 2, 5, 3, 3, 0, NULL),
(4, 2, 1, 2, 2, 0, NULL),
(5, 3, 3, 3, 3, 0, NULL),
(6, 3, 4, 3, 3, 0, NULL),
(7, 3, 5, 3, 3, 0, NULL),
(8, 3, 1, 2, 2, 0, NULL),
(9, 4, 3, 2, 2, 0, NULL),
(10, 4, 4, 2, 2, 0, NULL),
(11, 4, 6, 5, 5, 0, NULL),
(12, 4, 5, 2, 2, 0, NULL),
(13, 4, 1, 2, 2, 0, NULL),
(14, 5, 3, 2, 2, 0, NULL),
(15, 5, 4, 2, 2, 0, NULL),
(16, 5, 6, 5, 5, 0, NULL),
(17, 5, 5, 2, 2, 0, NULL),
(18, 5, 1, 2, 2, 0, NULL),
(19, 6, 7, 10, 10, 0, NULL),
(20, 6, 3, 2, 2, 0, NULL),
(21, 6, 4, 2, 2, 0, NULL),
(22, 6, 6, 5, 5, 0, NULL),
(23, 6, 5, 2, 2, 0, NULL),
(24, 6, 1, 2, 2, 0, NULL),
(25, 7, 7, 10, 10, 0, NULL),
(26, 7, 4, 2, 2, 0, NULL),
(27, 7, 3, 2, 2, 0, NULL),
(28, 7, 6, 5, 5, 0, NULL),
(29, 7, 5, 2, 2, 0, NULL),
(30, 7, 1, 2, 2, 0, NULL),
(31, 8, 7, 9, 9, 0, NULL),
(32, 8, 8, 10, 10, 0, NULL),
(33, 8, 13, 21, 21, 0, NULL),
(34, 8, 18, 10, 10, 0, NULL),
(35, 8, 15, 10, 10, 0, NULL),
(36, 8, 6, 10, 10, 0, NULL),
(37, 8, 2, 3, 3, 0, NULL),
(38, 8, 3, 3, 3, 0, NULL),
(39, 8, 4, 3, 3, 0, NULL),
(40, 8, 14, 10, 10, 0, NULL),
(41, 8, 12, 10, 10, 0, NULL),
(42, 8, 10, 10, 10, 0, NULL),
(43, 8, 11, 10, 10, 0, NULL),
(44, 8, 16, 10, 10, 0, NULL),
(45, 8, 17, 10, 10, 0, NULL),
(46, 8, 5, 3, 3, 0, NULL),
(47, 8, 1, 3, 3, 0, NULL),
(48, 8, 9, 11, 11, 0, NULL),
(49, 8, 20, 10, 10, 0, NULL),
(50, 8, 21, 9, 9, 0, NULL),
(51, 8, 19, 10, 10, 0, NULL),
(52, 9, 7, 9, 9, 0, NULL),
(53, 9, 8, 10, 10, 0, NULL),
(54, 9, 18, 10, 10, 0, NULL),
(55, 9, 13, 21, 21, 0, NULL),
(56, 9, 15, 10, 10, 0, NULL),
(57, 9, 6, 10, 10, 0, NULL),
(58, 9, 3, 3, 3, 0, NULL),
(59, 9, 2, 3, 3, 0, NULL),
(60, 9, 4, 3, 3, 0, NULL),
(61, 9, 14, 10, 10, 0, NULL),
(62, 9, 12, 10, 10, 0, NULL),
(63, 9, 10, 10, 10, 0, NULL),
(64, 9, 11, 10, 10, 0, NULL),
(65, 9, 17, 10, 10, 0, NULL),
(66, 9, 16, 10, 10, 0, NULL),
(67, 9, 5, 3, 3, 0, NULL),
(68, 9, 1, 3, 3, 0, NULL),
(69, 9, 20, 10, 10, 0, NULL),
(70, 9, 9, 11, 11, 0, NULL),
(71, 9, 21, 9, 9, 0, NULL),
(72, 9, 19, 10, 10, 0, NULL),
(73, 10, 7, 8, 8, 0, NULL),
(74, 10, 8, 8, 8, 0, NULL),
(75, 10, 13, 21, 21, 0, NULL),
(76, 10, 18, 10, 10, 0, NULL),
(77, 10, 15, 10, 10, 0, NULL),
(78, 10, 6, 10, 10, 0, NULL),
(79, 10, 2, 3, 3, 0, NULL),
(80, 10, 3, 3, 3, 0, NULL),
(81, 10, 4, 3, 3, 0, NULL),
(82, 10, 14, 10, 10, 0, NULL),
(83, 10, 12, 10, 10, 0, NULL),
(84, 10, 10, 10, 10, 0, NULL),
(85, 10, 11, 10, 10, 0, NULL),
(86, 10, 16, 10, 10, 0, NULL),
(87, 10, 17, 10, 10, 0, NULL),
(88, 10, 5, 3, 3, 0, NULL),
(89, 10, 1, 3, 3, 0, NULL),
(90, 10, 9, 11, 11, 0, NULL),
(91, 10, 20, 10, 10, 0, NULL),
(92, 10, 21, 9, 9, 0, NULL),
(93, 10, 19, 10, 10, 0, NULL),
(94, 11, 7, 8, 8, 0, NULL),
(95, 11, 8, 8, 8, 0, NULL),
(96, 11, 13, 21, 21, 0, NULL),
(97, 11, 18, 10, 10, 0, NULL),
(98, 11, 15, 10, 10, 0, NULL),
(99, 11, 6, 10, 10, 0, NULL),
(100, 11, 2, 3, 3, 0, NULL),
(101, 11, 3, 3, 3, 0, NULL),
(102, 11, 4, 3, 3, 0, NULL),
(103, 11, 14, 10, 10, 0, NULL),
(104, 11, 12, 10, 10, 0, NULL),
(105, 11, 10, 10, 10, 0, NULL),
(106, 11, 11, 10, 10, 0, NULL),
(107, 11, 16, 10, 10, 0, NULL),
(108, 11, 17, 10, 10, 0, NULL),
(109, 11, 5, 3, 3, 0, NULL),
(110, 11, 1, 3, 3, 0, NULL),
(111, 11, 9, 11, 11, 0, NULL),
(112, 11, 20, 10, 10, 0, NULL),
(113, 11, 21, 9, 9, 0, NULL),
(114, 11, 19, 10, 10, 0, NULL),
(115, 12, 7, 6, 6, 0, NULL),
(116, 12, 8, 9, 9, 0, NULL),
(117, 12, 13, 22, 22, 0, NULL),
(118, 12, 18, 10, 10, 0, NULL),
(119, 12, 15, 10, 10, 0, NULL),
(120, 12, 6, 10, 10, 0, NULL),
(121, 12, 2, 3, 3, 0, NULL),
(122, 12, 3, 3, 3, 0, NULL),
(123, 12, 4, 3, 3, 0, NULL),
(124, 12, 14, 10, 10, 0, NULL),
(125, 12, 12, 10, 10, 0, NULL),
(126, 12, 10, 10, 10, 0, NULL),
(127, 12, 11, 10, 10, 0, NULL),
(128, 12, 16, 10, 10, 0, NULL),
(129, 12, 17, 10, 10, 0, NULL),
(130, 12, 5, 3, 3, 0, NULL),
(131, 12, 1, 44, 44, 0, NULL),
(132, 12, 9, 11, 11, 0, NULL),
(133, 12, 20, 10, 10, 0, NULL),
(134, 12, 21, 8, 8, 0, NULL),
(135, 12, 19, 9, 9, 0, NULL),
(136, 13, 7, 6, 6, 0, NULL),
(137, 13, 8, 9, 9, 0, NULL),
(138, 13, 13, 22, 22, 0, NULL),
(139, 13, 18, 10, 10, 0, NULL),
(140, 13, 15, 10, 10, 0, NULL),
(141, 13, 6, 10, 10, 0, NULL),
(142, 13, 2, 3, 3, 0, NULL),
(143, 13, 3, 3, 3, 0, NULL),
(144, 13, 4, 3, 3, 0, NULL),
(145, 13, 14, 10, 10, 0, NULL),
(146, 13, 12, 10, 10, 0, NULL),
(147, 13, 10, 10, 10, 0, NULL),
(148, 13, 11, 10, 10, 0, NULL),
(149, 13, 16, 10, 10, 0, NULL),
(150, 13, 17, 10, 10, 0, NULL),
(151, 13, 5, 3, 3, 0, NULL),
(152, 13, 1, 44, 44, 0, NULL),
(153, 13, 9, 11, 11, 0, NULL),
(154, 13, 20, 10, 10, 0, NULL),
(155, 13, 21, 8, 8, 0, NULL),
(156, 13, 19, 9, 9, 0, NULL),
(157, 14, 8, 7, 7, 0, NULL),
(158, 14, 13, 22, 22, 0, NULL),
(159, 14, 18, 10, 10, 0, NULL),
(160, 14, 15, 10, 10, 0, NULL),
(161, 14, 6, 10, 10, 0, NULL),
(162, 14, 3, 10, 10, 0, NULL),
(163, 14, 4, 3, 3, 0, NULL),
(164, 14, 2, 2, 2, 0, NULL),
(165, 14, 14, 9, 9, 0, NULL),
(166, 14, 12, 10, 10, 0, NULL),
(167, 14, 10, 10, 10, 0, NULL),
(168, 14, 11, 10, 10, 0, NULL),
(169, 14, 16, 10, 10, 0, NULL),
(170, 14, 17, 10, 10, 0, NULL),
(171, 14, 23, 10, 10, 0, NULL),
(172, 14, 5, 3, 3, 0, NULL),
(173, 14, 1, 3, 3, 0, NULL),
(174, 14, 9, 11, 11, 0, NULL),
(175, 14, 20, 10, 10, 0, NULL),
(176, 14, 21, 2, 2, 0, NULL),
(177, 14, 19, 5, 5, 0, NULL),
(178, 14, 22, 4, 4, 0, NULL),
(179, 15, 8, 7, 7, 0, NULL),
(180, 15, 18, 10, 10, 0, NULL),
(181, 15, 13, 22, 22, 0, NULL),
(182, 15, 15, 10, 10, 0, NULL),
(183, 15, 6, 10, 10, 0, NULL),
(184, 15, 2, 2, 2, 0, NULL),
(185, 15, 4, 3, 3, 0, NULL),
(186, 15, 3, 10, 10, 0, NULL),
(187, 15, 14, 9, 9, 0, NULL),
(188, 15, 12, 10, 10, 0, NULL),
(189, 15, 10, 10, 10, 0, NULL),
(190, 15, 11, 10, 10, 0, NULL),
(191, 15, 17, 10, 10, 0, NULL),
(192, 15, 16, 10, 10, 0, NULL),
(193, 15, 23, 10, 10, 0, NULL),
(194, 15, 5, 3, 3, 0, NULL),
(195, 15, 1, 3, 3, 0, NULL),
(196, 15, 20, 10, 10, 0, NULL),
(197, 15, 9, 11, 11, 0, NULL),
(198, 15, 21, 2, 2, 0, NULL),
(199, 15, 19, 5, 5, 0, NULL),
(200, 15, 22, 4, 4, 0, NULL),
(201, 16, 13, 18, 18, 0, NULL),
(202, 16, 18, 10, 10, 0, NULL),
(203, 16, 15, 4, 4, 0, NULL),
(204, 16, 6, 9, 9, 0, NULL),
(205, 16, 3, 9, 9, 0, NULL),
(206, 16, 4, 3, 3, 0, NULL),
(207, 16, 14, 9, 9, 0, NULL),
(208, 16, 12, 10, 10, 0, NULL),
(209, 16, 10, 10, 10, 0, NULL),
(210, 16, 11, 10, 10, 0, NULL),
(211, 16, 16, 10, 10, 0, NULL),
(212, 16, 17, 10, 10, 0, NULL),
(213, 16, 23, 7, 7, 0, NULL),
(214, 16, 5, 3, 3, 0, NULL),
(215, 16, 1, 2, 2, 0, NULL),
(216, 16, 9, 11, 11, 0, NULL),
(217, 16, 20, 10, 10, 0, NULL),
(218, 16, 19, 5, 5, 0, NULL),
(219, 16, 22, 4, 4, 0, NULL),
(220, 17, 13, 18, 18, 0, NULL),
(221, 17, 18, 10, 10, 0, NULL),
(222, 17, 15, 4, 4, 0, NULL),
(223, 17, 6, 9, 9, 0, NULL),
(224, 17, 4, 3, 3, 0, NULL),
(225, 17, 3, 9, 9, 0, NULL),
(226, 17, 14, 9, 9, 0, NULL),
(227, 17, 12, 10, 10, 0, NULL),
(228, 17, 10, 10, 10, 0, NULL),
(229, 17, 11, 10, 10, 0, NULL),
(230, 17, 17, 10, 10, 0, NULL),
(231, 17, 16, 10, 10, 0, NULL),
(232, 17, 23, 7, 7, 0, NULL),
(233, 17, 5, 3, 3, 0, NULL),
(234, 17, 1, 2, 2, 0, NULL),
(235, 17, 20, 10, 10, 0, NULL),
(236, 17, 9, 11, 11, 0, NULL),
(237, 17, 19, 5, 5, 0, NULL),
(238, 17, 22, 4, 4, 0, NULL),
(239, 18, 13, 18, 18, 0, NULL),
(240, 18, 18, 10, 10, 0, NULL),
(241, 18, 24, 9, 9, 0, NULL),
(242, 18, 15, 4, 4, 0, NULL),
(243, 18, 6, 9, 9, 0, NULL),
(244, 18, 3, 9, 9, 0, NULL),
(245, 18, 4, 3, 3, 0, NULL),
(246, 18, 14, 8, 8, 0, NULL),
(247, 18, 12, 9, 9, 0, NULL),
(248, 18, 10, 10, 10, 0, NULL),
(249, 18, 11, 10, 10, 0, NULL),
(250, 18, 16, 10, 10, 0, NULL),
(251, 18, 17, 9, 9, 0, NULL),
(252, 18, 23, 6, 6, 0, NULL),
(253, 18, 5, 3, 3, 0, NULL),
(254, 18, 1, 2, 2, 0, NULL),
(255, 18, 9, 11, 11, 0, NULL),
(256, 18, 20, 10, 10, 0, NULL),
(257, 18, 19, 2, 2, 0, NULL),
(258, 18, 22, 3, 3, 0, NULL),
(259, 19, 13, 18, 18, 0, NULL),
(260, 19, 18, 10, 10, 0, NULL),
(261, 19, 15, 4, 4, 0, NULL),
(262, 19, 24, 9, 9, 0, NULL),
(263, 19, 6, 9, 9, 0, NULL),
(264, 19, 4, 3, 3, 0, NULL),
(265, 19, 3, 9, 9, 0, NULL),
(266, 19, 14, 8, 8, 0, NULL),
(267, 19, 12, 9, 9, 0, NULL),
(268, 19, 10, 10, 10, 0, NULL),
(269, 19, 11, 10, 10, 0, NULL),
(270, 19, 16, 10, 10, 0, NULL),
(271, 19, 17, 9, 9, 0, NULL),
(272, 19, 23, 6, 6, 0, NULL),
(273, 19, 5, 3, 3, 0, NULL),
(274, 19, 1, 2, 2, 0, NULL),
(275, 19, 20, 10, 10, 0, NULL),
(276, 19, 9, 11, 11, 0, NULL),
(277, 19, 19, 2, 2, 0, NULL),
(278, 19, 22, 3, 3, 0, NULL),
(279, 20, 13, 17, 17, 0, NULL),
(280, 20, 18, 10, 10, 0, NULL),
(281, 20, 6, 5, 5, 0, NULL),
(282, 20, 3, 9, 9, 0, NULL),
(283, 20, 4, 3, 3, 0, NULL),
(284, 20, 14, 8, 8, 0, NULL),
(285, 20, 10, 10, 10, 0, NULL),
(286, 20, 16, 9, 9, 0, NULL),
(287, 20, 17, 8, 8, 0, NULL),
(288, 20, 5, 3, 3, 0, NULL),
(289, 20, 1, 2, 2, 0, NULL),
(290, 20, 9, 11, 11, 0, NULL),
(291, 20, 20, 10, 10, 0, NULL),
(292, 21, 13, 17, 17, 0, NULL),
(293, 21, 18, 10, 10, 0, NULL),
(294, 21, 6, 5, 5, 0, NULL),
(295, 21, 3, 9, 9, 0, NULL),
(296, 21, 4, 3, 3, 0, NULL),
(297, 21, 14, 8, 8, 0, NULL),
(298, 21, 10, 10, 10, 0, NULL),
(299, 21, 16, 9, 9, 0, NULL),
(300, 21, 17, 8, 8, 0, NULL),
(301, 21, 5, 3, 3, 0, NULL),
(302, 21, 1, 2, 2, 0, NULL),
(303, 21, 9, 11, 11, 0, NULL),
(304, 21, 20, 10, 10, 0, NULL),
(305, 22, 13, 15, 15, 0, NULL),
(306, 22, 18, 10, 10, 0, NULL),
(307, 22, 6, 5, 5, 0, NULL),
(308, 22, 3, 9, 9, 0, NULL),
(309, 22, 4, 3, 3, 0, NULL),
(310, 22, 14, 8, 8, 0, NULL),
(311, 22, 10, 9, 9, 0, NULL),
(312, 22, 16, 9, 9, 0, NULL),
(313, 22, 17, 8, 8, 0, NULL),
(314, 22, 5, 3, 3, 0, NULL),
(315, 22, 1, 2, 2, 0, NULL),
(316, 22, 9, 11, 11, 0, NULL),
(317, 22, 20, 10, 10, 0, NULL),
(318, 23, 13, 15, 15, 0, NULL),
(319, 23, 18, 10, 10, 0, NULL),
(320, 23, 6, 5, 5, 0, NULL),
(321, 23, 3, 9, 9, 0, NULL),
(322, 23, 4, 3, 3, 0, NULL),
(323, 23, 14, 8, 8, 0, NULL),
(324, 23, 10, 9, 9, 0, NULL),
(325, 23, 16, 9, 9, 0, NULL),
(326, 23, 17, 8, 8, 0, NULL),
(327, 23, 5, 3, 3, 0, NULL),
(328, 23, 1, 2, 2, 0, NULL),
(329, 23, 9, 11, 11, 0, NULL),
(330, 23, 20, 10, 10, 0, NULL),
(331, 24, 13, 15, 15, 0, NULL),
(332, 24, 18, 10, 10, 0, NULL),
(333, 24, 6, 5, 5, 0, NULL),
(334, 24, 3, 9, 9, 0, NULL),
(335, 24, 4, 3, 3, 0, NULL),
(336, 24, 14, 8, 8, 0, NULL),
(337, 24, 10, 9, 9, 0, NULL),
(338, 24, 16, 9, 9, 0, NULL),
(339, 24, 17, 8, 8, 0, NULL),
(340, 24, 5, 3, 3, 0, NULL),
(341, 24, 1, 2, 2, 0, NULL),
(342, 24, 9, 11, 11, 0, NULL),
(343, 24, 20, 10, 10, 0, NULL),
(344, 25, 13, 15, 15, 0, NULL),
(345, 25, 18, 10, 10, 0, NULL),
(346, 25, 6, 5, 5, 0, NULL),
(347, 25, 3, 9, 9, 0, NULL),
(348, 25, 4, 3, 3, 0, NULL),
(349, 25, 14, 8, 8, 0, NULL),
(350, 25, 10, 9, 9, 0, NULL),
(351, 25, 16, 9, 9, 0, NULL),
(352, 25, 17, 8, 8, 0, NULL),
(353, 25, 5, 3, 3, 0, NULL),
(354, 25, 1, 2, 2, 0, NULL),
(355, 25, 9, 11, 11, 0, NULL),
(356, 25, 20, 10, 10, 0, NULL),
(357, 26, 13, 15, 15, 0, NULL),
(358, 26, 18, 10, 10, 0, NULL),
(359, 26, 6, 5, 5, 0, NULL),
(360, 26, 3, 9, 9, 0, NULL),
(361, 26, 4, 3, 3, 0, NULL),
(362, 26, 14, 8, 8, 0, NULL),
(363, 26, 10, 9, 9, 0, NULL),
(364, 26, 16, 9, 9, 0, NULL),
(365, 26, 17, 8, 8, 0, NULL),
(366, 26, 5, 3, 3, 0, NULL),
(367, 26, 1, 2, 2, 0, NULL),
(368, 26, 9, 11, 11, 0, NULL),
(369, 26, 20, 10, 10, 0, NULL),
(370, 27, 13, 15, 15, 0, NULL),
(371, 27, 18, 10, 10, 0, NULL),
(372, 27, 6, 5, 5, 0, NULL),
(373, 27, 3, 9, 9, 0, NULL),
(374, 27, 4, 3, 3, 0, NULL),
(375, 27, 14, 8, 8, 0, NULL),
(376, 27, 10, 9, 9, 0, NULL),
(377, 27, 16, 9, 9, 0, NULL),
(378, 27, 17, 8, 8, 0, NULL),
(379, 27, 5, 3, 3, 0, NULL),
(380, 27, 1, 2, 2, 0, NULL),
(381, 27, 9, 11, 11, 0, NULL),
(382, 27, 20, 10, 10, 0, NULL),
(383, 28, 13, 15, 15, 0, NULL),
(384, 28, 18, 10, 10, 0, NULL),
(385, 28, 6, 2, 2, 0, NULL),
(386, 28, 3, 9, 9, 0, NULL),
(387, 28, 4, 3, 3, 0, NULL),
(388, 28, 14, 8, 8, 0, NULL),
(389, 28, 10, 9, 9, 0, NULL),
(390, 28, 16, 9, 9, 0, NULL),
(391, 28, 17, 8, 8, 0, NULL),
(392, 28, 5, 3, 3, 0, NULL),
(393, 28, 1, 2, 2, 0, NULL),
(394, 28, 9, 11, 11, 0, NULL),
(395, 28, 20, 10, 10, 0, NULL),
(396, 29, 13, 15, 15, 0, NULL),
(397, 29, 18, 10, 10, 0, NULL),
(398, 29, 6, 2, 2, 0, NULL),
(399, 29, 3, 9, 9, 0, NULL),
(400, 29, 4, 3, 3, 0, NULL),
(401, 29, 14, 8, 8, 0, NULL),
(402, 29, 10, 9, 9, 0, NULL),
(403, 29, 16, 9, 9, 0, NULL),
(404, 29, 17, 8, 8, 0, NULL),
(405, 29, 5, 3, 3, 0, NULL),
(406, 29, 1, 2, 2, 0, NULL),
(407, 29, 9, 11, 11, 0, NULL),
(408, 29, 20, 10, 10, 0, NULL),
(409, 30, 13, 15, 15, 0, NULL),
(410, 30, 18, 10, 10, 0, NULL),
(411, 30, 6, 2, 2, 0, NULL),
(412, 30, 3, 9, 9, 0, NULL),
(413, 30, 4, 3, 3, 0, NULL),
(414, 30, 14, 8, 8, 0, NULL),
(415, 30, 10, 9, 9, 0, NULL),
(416, 30, 16, 9, 9, 0, NULL),
(417, 30, 17, 8, 8, 0, NULL),
(418, 30, 5, 3, 3, 0, NULL),
(419, 30, 1, 2, 2, 0, NULL),
(420, 30, 9, 11, 11, 0, NULL),
(421, 30, 20, 10, 10, 0, NULL),
(422, 31, 13, 15, 15, 0, NULL),
(423, 31, 18, 10, 10, 0, NULL),
(424, 31, 6, 2, 2, 0, NULL),
(425, 31, 3, 9, 9, 0, NULL),
(426, 31, 4, 3, 3, 0, NULL),
(427, 31, 14, 8, 8, 0, NULL),
(428, 31, 10, 9, 9, 0, NULL),
(429, 31, 16, 9, 9, 0, NULL),
(430, 31, 17, 8, 8, 0, NULL),
(431, 31, 5, 3, 3, 0, NULL),
(432, 31, 1, 2, 2, 0, NULL),
(433, 31, 9, 11, 11, 0, NULL),
(434, 31, 20, 10, 10, 0, NULL),
(435, 32, 7, 4, 4, 0, NULL),
(436, 32, 13, 14, 14, 0, NULL),
(437, 32, 18, 10, 10, 0, NULL),
(438, 32, 15, 8, 8, 0, NULL),
(439, 32, 6, 10, 10, 0, NULL),
(440, 32, 3, 9, 9, 0, NULL),
(441, 32, 4, 3, 3, 0, NULL),
(442, 32, 2, 10, 10, 0, NULL),
(443, 32, 14, 8, 8, 0, NULL),
(444, 32, 12, 8, 8, 0, NULL),
(445, 32, 10, 9, 9, 0, NULL),
(446, 32, 16, 9, 9, 0, NULL),
(447, 32, 17, 8, 8, 0, NULL),
(448, 32, 5, 3, 3, 0, NULL),
(449, 32, 1, 2, 2, 0, NULL),
(450, 32, 9, 11, 11, 0, NULL),
(451, 32, 20, 10, 10, 0, NULL),
(452, 33, 7, 4, 4, 0, NULL),
(453, 33, 18, 10, 10, 0, NULL),
(454, 33, 13, 14, 14, 0, NULL),
(455, 33, 15, 8, 8, 0, NULL),
(456, 33, 6, 10, 10, 0, NULL),
(457, 33, 2, 10, 10, 0, NULL),
(458, 33, 4, 3, 3, 0, NULL),
(459, 33, 3, 9, 9, 0, NULL),
(460, 33, 14, 8, 8, 0, NULL),
(461, 33, 12, 8, 8, 0, NULL),
(462, 33, 10, 9, 9, 0, NULL),
(463, 33, 16, 9, 9, 0, NULL),
(464, 33, 17, 8, 8, 0, NULL),
(465, 33, 5, 3, 3, 0, NULL),
(466, 33, 1, 2, 2, 0, NULL),
(467, 33, 20, 10, 10, 0, NULL),
(468, 33, 9, 11, 11, 0, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `cart_action_logs`
--

CREATE TABLE `cart_action_logs` (
  `log_id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `action_type` varchar(50) DEFAULT NULL,
  `item_details` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `cart_action_logs`
--

INSERT INTO `cart_action_logs` (`log_id`, `user_id`, `action_type`, `item_details`, `created_at`) VALUES
(2, 8, 'Remove Item', 'Removed 2 pcs of New Balance NB 530 (9US / White Silver Grey)', '2026-09-14 23:15:03'),
(3, 8, 'Remove Item', 'Removed 2 pcs of New Balance NB 530 (9US / White Silver Grey)', '2026-09-15 12:37:19'),
(4, 8, 'Remove Item', 'Removed 1 pc of New Balance NB 530 (9US / White Silver Grey)', '2026-09-26 06:36:06'),
(5, 8, 'Remove Item', 'Removed 1 pc of Nike Air Force1 (10US / Triple White)', '2026-09-26 06:36:13'),
(6, 8, 'Reduce Quantity', 'Reduced 1 pc of Nike Air Force1 (10 / US / Triple White) (From 2 to 1)', '2026-09-26 06:40:14'),
(7, 8, 'Reduce Quantity', 'Reduced 1 pc of Nike Air Force1 (10 / US / Triple White) (From 2 to 1)', '2026-09-26 07:28:14'),
(8, 8, 'Remove Item', 'Removed 2 pcs of Nike GT Cut Academy (10 / US / Black Alabaster)', '2026-09-26 07:28:25'),
(9, 8, 'CLEAR_CART', 'Cleared Cart: Nike Air Force1 (10 / US / Triple White) x1, Nike Air Jordan 4 (10US / Pure Money) x1', '2026-09-26 07:28:34'),
(10, 1, 'approve', '', '2026-09-26 11:31:32'),
(11, 1, 'approve', '', '2026-09-26 17:58:46'),
(12, 1, 'approve', '', '2026-09-27 01:34:00');

-- --------------------------------------------------------

--
-- Table structure for table `category`
--

CREATE TABLE `category` (
  `Category_ID` int(11) NOT NULL,
  `Category_Name` varchar(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `category`
--

INSERT INTO `category` (`Category_ID`, `Category_Name`) VALUES
(3, 'Bag'),
(4, 'Jersey'),
(1, 'Shoes'),
(2, 'Slides'),
(6, 'Sock-Freebies'),
(5, 'Socks');

-- --------------------------------------------------------

--
-- Table structure for table `chat_messages`
--

CREATE TABLE `chat_messages` (
  `Message_ID` int(11) NOT NULL,
  `Customer_ID` int(11) NOT NULL,
  `Order_ID` int(11) DEFAULT NULL,
  `Sender_Type` enum('CUSTOMER','CASHIER','SYSTEM') NOT NULL DEFAULT 'CUSTOMER',
  `Sender_ID` int(11) DEFAULT NULL,
  `Message` text NOT NULL,
  `Attachment_Path` varchar(500) DEFAULT NULL,
  `Attachment_Type` enum('image','video','file') DEFAULT NULL,
  `Attachment_Name` varchar(255) DEFAULT NULL,
  `Attachment_Size` bigint(20) DEFAULT NULL,
  `Reply_To` int(11) DEFAULT NULL,
  `Is_Read` tinyint(1) NOT NULL DEFAULT 0,
  `Created_At` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `chat_messages`
--

INSERT INTO `chat_messages` (`Message_ID`, `Customer_ID`, `Order_ID`, `Sender_Type`, `Sender_ID`, `Message`, `Attachment_Path`, `Attachment_Type`, `Attachment_Name`, `Attachment_Size`, `Reply_To`, `Is_Read`, `Created_At`) VALUES
(1, 49, NULL, 'CASHIER', 8, 'hello', NULL, NULL, NULL, NULL, NULL, 0, '2026-09-21 09:16:23'),
(2, 16, NULL, 'CUSTOMER', 16, 'hi', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-21 09:35:50'),
(3, 16, NULL, 'CUSTOMER', 16, 'hi', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-21 09:49:12'),
(4, 16, NULL, 'CASHIER', 8, 'hi', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-21 11:07:47'),
(5, 16, NULL, 'CUSTOMER', 16, 'hello po', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-21 11:09:00'),
(6, 16, NULL, 'CUSTOMER', 16, 'hiee', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-21 11:10:58'),
(7, 16, NULL, 'CUSTOMER', 16, 'hi', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-21 11:32:03'),
(8, 16, NULL, 'CUSTOMER', 16, 'question lang po sa order ko', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-21 12:08:38'),
(9, 16, NULL, 'CASHIER', 8, 'hello, yes. regarding po sa order nyo. ito po yong delivery link', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-21 12:15:55'),
(10, 16, NULL, 'CUSTOMER', 16, 'noted po yan. thank you po!', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-21 12:16:14'),
(11, 16, NULL, 'CUSTOMER', 16, 'hello', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-21 13:23:19'),
(12, 16, NULL, 'CUSTOMER', 16, 'hi', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-21 14:08:55'),
(13, 19, NULL, 'CASHIER', 8, 'hello, is this francine?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-21 16:16:10'),
(14, 22, NULL, 'CASHIER', 8, 'hi ,', NULL, NULL, NULL, NULL, NULL, 0, '2026-09-21 16:16:21'),
(15, 17, NULL, 'CUSTOMER', 17, 'hello po, update po sa order ko?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 06:58:04'),
(16, 17, NULL, 'CASHIER', 8, 'hi', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 06:58:26'),
(17, 17, NULL, 'CUSTOMER', 17, 'hi', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 06:58:33'),
(18, 17, NULL, 'CASHIER', 8, 'https://shop.kicksonthesouth.store/profile.php', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 07:42:42'),
(19, 17, NULL, 'CUSTOMER', 17, 'How can I place an order?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:09:12'),
(20, 17, NULL, 'SYSTEM', NULL, 'Simply browse our products, add items to your cart, and proceed to checkout. Choose your payment method (GCash or PayMaya), upload your proof of payment, and we\'ll process your order right away.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:09:12'),
(21, 17, NULL, 'CUSTOMER', 17, 'What products do you sell?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:09:15'),
(22, 17, NULL, 'SYSTEM', NULL, 'We sell a wide variety of sneakers, shoes, and footwear from popular brands. We also offer free socks with every shoe purchase, subject to stock availability.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:09:15'),
(23, 17, NULL, 'CUSTOMER', 17, 'How much is the shipping fee?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:23:54'),
(24, 17, NULL, 'SYSTEM', NULL, 'Shipping fees vary depending on your delivery location. The exact shipping fee will be shown in your order tracking once your order status reaches \"Out for Delivery.\"', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:23:54'),
(25, 17, NULL, 'CUSTOMER', 17, 'What products do you sell?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:43:32'),
(26, 17, NULL, 'SYSTEM', NULL, 'We sell a wide variety of sneakers, shoes, and footwear from popular brands. We also offer free socks with every shoe purchase, subject to stock availability.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:43:32'),
(27, 17, NULL, 'CUSTOMER', 17, 'What payment methods do you accept?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:43:38'),
(28, 17, NULL, 'SYSTEM', NULL, 'We accept GCash and PayMaya as our payment methods. You can pay by scanning the QR code provided during checkout and uploading your proof of payment.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:43:38'),
(29, 17, NULL, 'CUSTOMER', 17, 'How much is the shipping fee?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:49:01'),
(30, 17, NULL, 'SYSTEM', NULL, 'Shipping fees vary depending on your delivery location. The exact shipping fee will be shown in your order tracking once your order status reaches \"Out for Delivery.\"', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:49:01'),
(31, 17, NULL, 'CUSTOMER', 17, 'How can I place an order?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:49:05'),
(32, 17, NULL, 'SYSTEM', NULL, 'Simply browse our products, add items to your cart, and proceed to checkout. Choose your payment method (GCash or PayMaya), upload your proof of payment, and we\'ll process your order right away.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:49:05'),
(33, 16, NULL, 'CUSTOMER', 16, 'Do you accept Cash on Delivery (COD)?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:50:39'),
(34, 16, NULL, 'SYSTEM', NULL, 'Product payment must be made upfront via GCash or PayMaya. However, the shipping fee is Cash on Delivery (COD) — you pay the rider directly upon delivery.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:50:39'),
(35, 16, NULL, 'CUSTOMER', 16, 'How much is the shipping fee?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:50:48'),
(36, 16, NULL, 'SYSTEM', NULL, 'Shipping fees vary depending on your delivery location. The exact shipping fee will be shown in your order tracking once your order status reaches \"Out for Delivery.\"', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:50:48'),
(37, 16, NULL, 'CUSTOMER', 16, 'What products do you sell?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:50:54'),
(38, 16, NULL, 'SYSTEM', NULL, 'We sell a wide variety of sneakers, shoes, and footwear from popular brands. We also offer free socks with every shoe purchase, subject to stock availability.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:50:54'),
(39, 17, NULL, 'CUSTOMER', 17, 'What products do you sell?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:51:46'),
(40, 17, NULL, 'SYSTEM', NULL, 'We sell a wide variety of sneakers, shoes, and footwear from popular brands. We also offer free socks with every shoe purchase, subject to stock availability.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:51:46'),
(41, 17, NULL, 'CUSTOMER', 17, 'How can I place an order?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:51:48'),
(42, 17, NULL, 'SYSTEM', NULL, 'Simply browse our products, add items to your cart, and proceed to checkout. Choose your payment method (GCash or PayMaya), upload your proof of payment, and we\'ll process your order right away.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:51:48'),
(43, 17, NULL, 'CUSTOMER', 17, 'How much is the shipping fee?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:51:53'),
(44, 17, NULL, 'SYSTEM', NULL, 'Shipping fees vary depending on your delivery location. The exact shipping fee will be shown in your order tracking once your order status reaches \"Out for Delivery.\"', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:51:53'),
(45, 17, NULL, 'CUSTOMER', 17, 'What products do you sell?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:51:55'),
(46, 17, NULL, 'SYSTEM', NULL, 'We sell a wide variety of sneakers, shoes, and footwear from popular brands. We also offer free socks with every shoe purchase, subject to stock availability.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:51:55'),
(47, 16, NULL, 'CUSTOMER', 16, 'How much is the shipping fee?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:54:06'),
(48, 16, NULL, 'SYSTEM', NULL, 'Shipping fees vary depending on your delivery location. The exact shipping fee will be shown in your order tracking once your order status reaches \"Out for Delivery.\"', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:54:06'),
(49, 16, NULL, 'CUSTOMER', 16, 'hi', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 08:54:12'),
(50, 17, NULL, 'CUSTOMER', 17, 'How can I place an order?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 09:10:45'),
(51, 17, NULL, 'SYSTEM', NULL, 'Simply browse our products, add items to your cart, and proceed to checkout. Choose your payment method (GCash or PayMaya), upload your proof of payment, and we\'ll process your order right away.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 09:10:45'),
(52, 17, NULL, 'CUSTOMER', 17, 'hello yes', NULL, NULL, NULL, NULL, 51, 1, '2026-09-22 09:22:01'),
(53, 17, NULL, 'CUSTOMER', 17, 'hello', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 09:30:34'),
(54, 17, NULL, 'CASHIER', 8, 'hello, yes eomnida', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 09:36:10'),
(55, 17, NULL, 'CUSTOMER', 17, 'hi', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 09:45:18'),
(56, 16, NULL, 'CUSTOMER', 16, 'How much is the shipping fee?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 09:49:01'),
(57, 16, NULL, 'SYSTEM', NULL, 'Shipping fees vary depending on your delivery location. The exact shipping fee will be shown in your order tracking once your order status reaches \"Out for Delivery.\"', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 09:49:01'),
(58, 17, NULL, 'CUSTOMER', 17, 'Do you accept Cash on Delivery (COD)?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 09:49:10'),
(59, 17, NULL, 'SYSTEM', NULL, 'Product payment must be made upfront via GCash or PayMaya. However, the shipping fee is Cash on Delivery (COD) — you pay the rider directly upon delivery.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 09:49:10'),
(60, 16, NULL, 'CUSTOMER', 16, 'How much is the shipping fee?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 09:52:57'),
(61, 16, NULL, 'SYSTEM', NULL, 'Shipping fees vary depending on your delivery location. The exact shipping fee will be shown in your order tracking once your order status reaches \"Out for Delivery.\"', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 09:52:57'),
(62, 16, NULL, 'CUSTOMER', 16, 'Do you accept Cash on Delivery (COD)?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 09:53:05'),
(63, 16, NULL, 'SYSTEM', NULL, 'Product payment must be made upfront via GCash or PayMaya. However, the shipping fee is Cash on Delivery (COD) — you pay the rider directly upon delivery.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 09:53:05'),
(64, 17, NULL, 'CUSTOMER', 17, 'What payment methods do you accept?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 10:57:01'),
(65, 17, NULL, 'SYSTEM', NULL, 'We accept GCash and PayMaya as our payment methods. You can pay by scanning the QR code provided during checkout and uploading your proof of payment.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 10:57:01'),
(66, 17, NULL, 'CUSTOMER', 17, 'How much is the shipping fee?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 10:57:11'),
(67, 17, NULL, 'SYSTEM', NULL, 'Shipping fees vary depending on your delivery location. The exact shipping fee will be shown in your order tracking once your order status reaches \"Out for Delivery.\"', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 10:57:11'),
(68, 17, NULL, 'CUSTOMER', 17, 'ito po', NULL, NULL, NULL, NULL, 66, 1, '2026-09-22 11:00:35'),
(69, 17, NULL, 'CUSTOMER', 17, 'Do you accept Cash on Delivery (COD)?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 11:05:53'),
(70, 17, NULL, 'SYSTEM', NULL, 'Product payment must be made upfront via GCash or PayMaya. However, the shipping fee is Cash on Delivery (COD) — you pay the rider directly upon delivery.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 11:05:53'),
(71, 17, NULL, 'CUSTOMER', 17, 'hi', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 11:12:34'),
(72, 17, NULL, 'CUSTOMER', 17, 'What payment methods do you accept?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 11:12:39'),
(73, 17, NULL, 'SYSTEM', NULL, 'We accept GCash and PayMaya as our payment methods. You can pay by scanning the QR code provided during checkout and uploading your proof of payment.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 11:12:39'),
(74, 17, NULL, 'CUSTOMER', 17, 'How much is the shipping fee?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 11:15:03'),
(75, 17, NULL, 'SYSTEM', NULL, 'Shipping fees vary depending on your delivery location. The exact shipping fee will be shown in your order tracking once your order status reaches \"Out for Delivery.\"', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 11:15:03'),
(76, 17, NULL, 'CUSTOMER', 17, 'hello', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 11:24:17'),
(77, 17, NULL, 'CUSTOMER', 17, 'Do you accept Cash on Delivery (COD)?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 11:24:19'),
(78, 17, NULL, 'SYSTEM', NULL, 'Product payment must be made upfront via GCash or PayMaya. However, the shipping fee is Cash on Delivery (COD) — you pay the rider directly upon delivery.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 11:24:19'),
(79, 17, NULL, 'CUSTOMER', 17, 'hellooooo', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 14:49:30'),
(80, 17, NULL, 'CUSTOMER', 17, 'How long does delivery take?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 14:49:48'),
(81, 17, NULL, 'SYSTEM', NULL, 'Delivery times depend on your location. You can track your order\'s progress in real-time through the order tracking feature in your account.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 14:49:48'),
(82, 17, NULL, 'CUSTOMER', 17, 'Do you accept Cash on Delivery (COD)?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 14:50:07'),
(83, 17, NULL, 'SYSTEM', NULL, 'Product payment must be made upfront via GCash or PayMaya. However, the shipping fee is Cash on Delivery (COD) — you pay the rider directly upon delivery.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 14:50:07'),
(84, 17, NULL, 'CUSTOMER', 17, 'What payment methods do you accept?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 14:50:14'),
(85, 17, NULL, 'SYSTEM', NULL, 'We accept GCash and PayMaya as our payment methods. You can pay by scanning the QR code provided during checkout and uploading your proof of payment.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 14:50:14'),
(86, 17, NULL, 'CUSTOMER', 17, 'How can I place an order?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 14:50:26'),
(87, 17, NULL, 'SYSTEM', NULL, 'Simply browse our products, add items to your cart, and proceed to checkout. Choose your payment method (GCash or PayMaya), upload your proof of payment, and we\'ll process your order right away.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 14:50:26'),
(88, 19, NULL, 'CUSTOMER', 19, 'Do you accept Cash on Delivery (COD)?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 18:10:19'),
(89, 19, NULL, 'SYSTEM', NULL, 'Product payment must be made upfront via GCash or PayMaya. However, the shipping fee is Cash on Delivery (COD) — you pay the rider directly upon delivery.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-22 18:10:19'),
(90, 17, NULL, 'CUSTOMER', 17, 'How much is the shipping fee?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-23 08:56:00'),
(91, 17, NULL, 'SYSTEM', NULL, 'Shipping fees vary depending on your delivery location. The exact shipping fee will be shown in your order tracking once your order status reaches \"Out for Delivery.\"', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-23 08:56:00'),
(92, 16, NULL, 'CUSTOMER', 16, 'hello', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-26 02:07:52'),
(93, 16, NULL, 'CUSTOMER', 16, 'What payment methods do you accept?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-26 02:07:54'),
(94, 16, NULL, 'SYSTEM', NULL, 'We accept GCash and PayMaya as our payment methods. You can pay by scanning the QR code provided during checkout and uploading your proof of payment.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-26 02:07:54'),
(95, 16, NULL, 'CUSTOMER', 16, 'ito po', NULL, NULL, NULL, NULL, 93, 1, '2026-09-26 02:07:59'),
(96, 19, NULL, 'CUSTOMER', 19, 'How can I place an order?', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-26 06:29:18'),
(97, 19, NULL, 'SYSTEM', NULL, 'Simply browse our products, add items to your cart, and proceed to checkout. Choose your payment method (GCash or PayMaya), upload your proof of payment, and we\'ll process your order right away.', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-26 06:29:18'),
(98, 19, NULL, 'CASHIER', 8, '', '/INVENTORY_SYSTEM/uploads/chat/chat_19__1790537200_e053d61ad662d2f3.png', 'image', 'act13.png', 2947, NULL, 1, '2026-09-27 19:26:40'),
(99, 19, NULL, 'CASHIER', 8, '', '/INVENTORY_SYSTEM/uploads/chat/chat_19__1790537956_065327b0960a4946.png', 'image', 'INSERTION.png', 10373, NULL, 1, '2026-09-27 19:39:16'),
(100, 19, NULL, 'CASHIER', 8, '', '/INVENTORY_SYSTEM/uploads/chat/chat_19__1790538310_e70eafa47c216be9.png', 'image', 'act11.png', 17006, NULL, 1, '2026-09-27 19:45:10'),
(101, 19, NULL, 'CUSTOMER', 19, 'd', NULL, NULL, NULL, NULL, NULL, 1, '2026-09-27 19:46:06'),
(102, 19, NULL, 'CASHIER', 8, '', '/INVENTORY_SYSTEM/uploads/chat/chat_19__1790538485_82716fabe3736c5c.png', 'image', 'Screenshot (14).png', 288870, NULL, 1, '2026-09-27 19:48:05'),
(103, 19, NULL, 'CUSTOMER', 19, '', '/INVENTORY_SYSTEM/uploads/chat/chat_19__1790538520_204a22b66491d496.png', 'image', 'Screenshot (8).png', 145651, NULL, 1, '2026-09-27 19:48:40'),
(104, 19, NULL, 'CUSTOMER', 19, '', '/INVENTORY_SYSTEM/uploads/chat/chat_19__1790538705_16268eda5f286d62.png', 'image', 'Screenshot (16).png', 168367, NULL, 1, '2026-09-27 19:51:45'),
(105, 19, NULL, 'CUSTOMER', 19, '', '/INVENTORY_SYSTEM/uploads/chat/chat_19__1790539084_7e46a7216233a1e1.png', 'image', 'Screenshot_2026-09-21_112155-removebg-preview.png', 371965, NULL, 1, '2026-09-27 19:58:04');

-- --------------------------------------------------------

--
-- Table structure for table `colors`
--

CREATE TABLE `colors` (
  `Color_ID` int(11) NOT NULL,
  `Color_Name` varchar(50) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `colors`
--

INSERT INTO `colors` (`Color_ID`, `Color_Name`) VALUES
(20, 'Amarillo'),
(1, 'Black'),
(12, 'Black Alabaster'),
(18, 'Black label'),
(8, 'Glitters'),
(7, 'Ice Blue'),
(9, 'Industrial Blue'),
(2, 'Metallic Red'),
(4, 'Metallic Silver'),
(19, 'Night Purple'),
(11, 'Pink'),
(13, 'Pinkies Up'),
(3, 'Pure Money'),
(10, 'Silver'),
(5, 'Triple White'),
(15, 'University Red'),
(6, 'White'),
(16, 'White Silver Grey'),
(14, 'Wolf Grey');

-- --------------------------------------------------------

--
-- Table structure for table `customer`
--

CREATE TABLE `customer` (
  `Customer_ID` int(11) NOT NULL,
  `First_Name` varchar(50) DEFAULT NULL,
  `Last_Name` varchar(50) DEFAULT NULL,
  `Username` varchar(100) DEFAULT NULL,
  `Email` varchar(200) DEFAULT NULL,
  `Password_Hash` varchar(255) DEFAULT NULL,
  `Is_Verified` tinyint(1) NOT NULL DEFAULT 0,
  `Gender` enum('Male','Female') DEFAULT NULL,
  `FB_Name` varchar(50) NOT NULL,
  `Contact_Number` varchar(15) DEFAULT NULL,
  `FB_Link` varchar(100) DEFAULT NULL,
  `Delivery_Address` varchar(100) DEFAULT NULL,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp(),
  `Full_Name` varchar(200) DEFAULT NULL,
  `Address` text DEFAULT NULL,
  `Address_Street` varchar(255) DEFAULT NULL,
  `Address_Barangay` varchar(255) DEFAULT NULL,
  `Address_City` varchar(255) DEFAULT NULL,
  `Address_Province` varchar(255) DEFAULT NULL,
  `Address_Postal` varchar(50) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `customer`
--

INSERT INTO `customer` (`Customer_ID`, `First_Name`, `Last_Name`, `Username`, `Email`, `Password_Hash`, `Is_Verified`, `Gender`, `FB_Name`, `Contact_Number`, `FB_Link`, `Delivery_Address`, `Created_At`, `Full_Name`, `Address`, `Address_Street`, `Address_Barangay`, `Address_City`, `Address_Province`, `Address_Postal`) VALUES
(16, 'Xyrylle', 'Matigaa', 'xxryie', '10franceeeee@gmail.com', '$2y$10$zHtt1P9CHkM.NkjYrwJo1.9myZ8PZMisncNn8UcnU95JTCPyuQOD2', 1, NULL, '', '09000008787', NULL, 'Blk 1 Lot 22\nBuli, City Of Muntinlupa\nMetro Manila, 1770', '2026-09-07 15:19:16', 'Xyrylle Matigaa', 'Blk 1 Lot 22\nBuli, City Of Muntinlupa\nMetro Manila, 1770', 'Blk 1 Lot 22', 'Buli', 'City Of Muntinlupa', 'Metro Manila', '1770'),
(17, 'Shoyou', 'Lasin', 'sho123', 'xyairelsnmtg@gmail.com', '$2y$10$n2HBp0bJ4xamUaj8RxLrD.EnIPgOan.sj.cBjm8g.sujrAiR9jZqK', 1, NULL, '', '09564613781', NULL, 'Blk 12 Lot 9\nPamplona Dos, City Of Las Piñas\nMetro Manila, 1740', '2026-09-08 07:30:54', 'Shoyou Lasin', 'Blk 12 Lot 9\nPamplona Dos, City Of Las Piñas\nMetro Manila, 1740', 'Blk 12 Lot 9', 'Pamplona Dos', 'City Of Las Piñas', 'Metro Manila', '1740'),
(18, 'Milliscent', 'Matiga', 'milliscent', 'milliscentmatiga131@gmail.com', '$2y$10$/kx4GHCInFYlW6hvXyFc0eLTrPq6GkCDk.swn9wma4tEPZU9cGYWa', 1, NULL, '', '09956497894', NULL, 'Saint Anthony street\nPilar, City Of Las Piñas\nMetro Manila, 1740', '2026-09-08 08:55:56', 'Milliscent Matiga', 'Saint Anthony street\nPilar, City Of Las Piñas\nMetro Manila, 1740', 'Saint Anthony street', 'Pilar', 'City Of Las Piñas', 'Metro Manila', '1740'),
(19, 'Francine', 'Obis', 'france', '10cineeeee@gmail.com', '$2y$10$g0M6hkjsmTXORT2uHDdVNOxdzxD.jHKlUML/VyJb2f8VE/Vv5n11u', 1, NULL, '', '09974736420', NULL, 'Blk 1 Lot 22\nSucat, City Of Muntinlupa\nMetro Manila, 1770', '2026-09-10 04:25:17', 'Francine Obis', 'Blk 1 Lot 22\nSucat, City Of Muntinlupa\nMetro Manila, 1770', 'Blk 1 Lot 22', 'Sucat', 'City Of Muntinlupa', 'Metro Manila', '1770'),
(20, 'Juan', 'Dela Cruz', 'juandc', 'shoyoumatiga@gmail.com', '$2y$10$DFoyj6h87r.YqbScuzZfZOWWowaExTHEbSQjlvQA/TW/8qfoSsf/.', 1, NULL, '', '09564604545', NULL, 'Blk 9 Lot 5\nElias Aldana, City Of Las Piñas\nMetro Manila, 1740', '2026-09-14 02:13:37', 'Juan Dela Cruz', 'Blk 9 Lot 5\nElias Aldana, City Of Las Piñas\nMetro Manila, 1740', 'Blk 9 Lot 5', 'Elias Aldana', 'City Of Las Piñas', 'Metro Manila', '1740'),
(21, 'Kathryn', 'Bernagul', 'kath089', 'biancatuazon2004@gmail.com', '$2y$10$SKh2C8hkQoA7HCux7gO1oeU8WIald7NAQFvTqfOjtiXzb3LtogU7u', 1, NULL, '', '09623948065', NULL, 'Lot 2, Block 4 Padilla Street\nPoblacion, City Of Muntinlupa\nMetro Manila, 1770', '2026-09-14 04:30:15', 'Kathryn Bernagul', 'Lot 2, Block 4 Padilla Street\nPoblacion, City Of Muntinlupa\nMetro Manila, 1770', 'Lot 2, Block 4 Padilla Street', 'Poblacion', 'City Of Muntinlupa', 'Metro Manila', '1770'),
(22, 'Vern', 'Cenardo', 'vern', 'vernalyncenardo@gmail.com', '$2y$10$rYZUk2xeAXYP9wUZuGelsuGHzBlimoNaBD/di29WeQh/ZqZtAAouy', 1, NULL, '', '09464848548', NULL, 'blk10 lot 7a\nBuswang New, Kalibo\nAklan, 5600', '2026-09-14 06:24:16', 'Vern Cenardo', 'blk10 lot 7a\nBuswang New, Kalibo\nAklan, 5600', 'blk10 lot 7a', 'Buswang New', 'Kalibo', 'Aklan', '5600'),
(23, 'Kc', 'Martin', 'krstina', 'krstinacxxndra@gmail.com', '$2y$10$TUhj/vyVEbPxt6/njUZIr.Fwj7EmgG4lSEYElEprCHdC/TDi3/Ud2', 1, NULL, '', '09054835748', NULL, 'blk 14 lot 7\nTunasan, City Of Muntinlupa\nMetro Manila, 1770', '2026-09-14 06:30:02', 'Kc Martin', 'blk 14 lot 7\nTunasan, City Of Muntinlupa\nMetro Manila, 1770', 'blk 14 lot 7', 'Tunasan', 'City Of Muntinlupa', 'Metro Manila', '1770'),
(24, 'Juan', 'Dela Cruz', 'JuanD', 'alonzojhon20@gmail.com', '$2y$10$A/dY9VnozlDm1YAhr77tVehIuKVsWFhqIU3eUaxlp2IuDSH8dJWQy', 1, NULL, '', '09690859306', NULL, '324\nSan Vicente, San Pedro City\nLaguna, 4023', '2026-09-14 06:46:28', 'Juan Dela Cruz', '324\nSan Vicente, San Pedro City\nLaguna, 4023', '324', 'San Vicente', 'San Pedro City', 'Laguna', '4023'),
(25, 'juan', 'Dela cruz', 'Juandclol', 'pafmarasigan@gmail.com', '$2y$10$kQw482c0xdf1yiV112B3seMUHbXZWnOwa8UdMh6ELrQ83X822WWQe', 1, NULL, '', '09995024132', NULL, 'Hah\nLibtec, Dolores\nAbra, 2801', '2026-09-14 06:46:35', 'juan Dela cruz', 'Hah\nLibtec, Dolores\nAbra, 2801', 'Hah', 'Libtec', 'Dolores', 'Abra', '2801'),
(26, 'Test', '20', 'Test20', 'mjhunerey28@gmail.com', '$2y$10$cTFZlEbRX.zUJGC7t4lGz.VblcWyu5YEGM8UGCmYTKLGtZMtsc5QG', 1, NULL, '', '09062328019', NULL, 'Test\nBinogsacan Lower, Guinobatan\nAlbay, 4503', '2026-09-14 06:46:45', 'Test 20', 'Test\nBinogsacan Lower, Guinobatan\nAlbay, 4503', 'Test', 'Binogsacan Lower', 'Guinobatan', 'Albay', '4503'),
(27, 'Ronnel', 'Vicente', 'Rjtv11', 'rjvicente099571@gmail.com', '$2y$10$qJmvBY8PW8.ctiCv0DRjh.q2l2IZB0BANcE6erFbyLlQAQjyNyx92', 1, NULL, '', '09300612185', NULL, '11\nCalutit, Bontoc\nMountain Province, 2616', '2026-09-14 06:56:00', 'Ronnel Vicente', '11\nCalutit, Bontoc\nMountain Province, 2616', '11', 'Calutit', 'Bontoc', 'Mountain Province', '2616'),
(28, 'Don', 'Alcala', 'deriq', 'alcala.derrickg9@gmail.com', '$2y$10$y7EzBAelcMSqsq5NKoeXLeWt9iE.8WUbCM916/YOXe20R2b7g/Kwy', 1, NULL, '', '09686800504', NULL, NULL, '2026-09-14 07:11:39', 'Don Alcala', NULL, NULL, NULL, NULL, NULL, NULL),
(29, 'Christian', 'Gragida', 'Yves', 'gragidachristian@gmail.com', '$2y$10$QtdgFKXMKF7XzMIrdOjEkuEHcgj5DNWyjh0ABU/tK8ZWI34Co8JN.', 1, NULL, '', '09392891424', NULL, '647 - A Narra Road Bayan-Bayanan\nSan Vicente, San Pedro City\nLaguna, 4023', '2026-09-14 07:11:49', 'Christian Gragida', '647 - A Narra Road Bayan-Bayanan\nSan Vicente, San Pedro City\nLaguna, 4023', '647 - A Narra Road Bayan-Bayanan', 'San Vicente', 'San Pedro City', 'Laguna', '4023'),
(30, 'Alexine', 'Comia', 'alexine', 'alxncomia@gmail.com', '$2y$10$l/7n/wLP0lzeNH35jpoZ.Om0VVgYo7jYX3NgQHC3khqmAnkFD/93K', 1, NULL, '', '09081811706', NULL, 'Arandia Street\nTunasan, City Of Muntinlupa\nMetro Manila, 1770', '2026-09-14 07:23:22', 'Alexine Comia', 'Arandia Street\nTunasan, City Of Muntinlupa\nMetro Manila, 1770', 'Arandia Street', 'Tunasan', 'City Of Muntinlupa', 'Metro Manila', '1770'),
(31, 'Marielle Joyce', 'Cuello', 'iyeljoyce13', 'iyeljoyce13@gmail.com', '$2y$10$U2Wab5bOHb6C/lGsR48Hs.8oOT2clPa8vkpd7pvzwAKOU.It8mrli', 1, NULL, '', '09561593054', NULL, 'Patdu Compound,\nPutatan, City Of Muntinlupa\nMetro Manila, 1770', '2026-09-14 07:23:54', 'Marielle Joyce Cuello', 'Patdu Compound,\nPutatan, City Of Muntinlupa\nMetro Manila, 1770', 'Patdu Compound,', 'Putatan', 'City Of Muntinlupa', 'Metro Manila', '1770'),
(32, 'MAT', 'Mag-usara', 'MAT\'S', 'magusaramathew1@gmail.com', '$2y$10$NLwjmxTPlkTwHXuhBn7KjuRD0u9TZwRCO4wcaZx8xgP0kUz/p7dt6', 1, NULL, '', '09092469697', NULL, NULL, '2026-09-14 07:41:06', 'MAT Mag-usara', NULL, NULL, NULL, NULL, NULL, NULL),
(33, 'John Gabriel', 'Galang', 'gabogabigabo', 'gab.galang2005@gmail.com', '$2y$10$On71ti4KHlFCx1/zc3ao.Of9m2N0yaSoF7pyFH4jjY2WknrEwr2v.', 1, NULL, '', '09293147373', NULL, 'summitville subdivision, gonzales compound\nPutatan, City Of Muntinlupa\nMetro Manila, 1770', '2026-09-14 07:51:17', 'John Gabriel Galang', 'summitville subdivision, gonzales compound\nPutatan, City Of Muntinlupa\nMetro Manila, 1770', 'summitville subdivision, gonzales compound', 'Putatan', 'City Of Muntinlupa', 'Metro Manila', '1770'),
(34, 'John Kyle', 'Agad', 'jkagad', 'agadjohnkyle@gmail.com', '$2y$10$CtiijnDI.Q5GrIAjzrr76OJi5or9tQWrb4Fuq2HlFdmxxuFDheo0q', 1, NULL, '', '09942780835', NULL, '11st\nSalagao, Ivana\nBatanes, 3902', '2026-09-14 07:52:32', 'John Kyle Agad', '11st\nSalagao, Ivana\nBatanes, 3902', '11st', 'Salagao', 'Ivana', 'Batanes', '3902'),
(35, 'Arianne', 'Adalia', 'Arianne', 'adaliaarianne72@gmail.com', '$2y$10$AedMk.PzKEZAvFdXxZ.yrO4wTd0pWVuMtA26fpfn.firJ6JGZ4BM2', 1, NULL, '', '09362545254', NULL, '15 acacia st\nBarangay Vi (Pob.), Mercedes\nCamarines Norte, 4601', '2026-09-14 07:55:43', 'Arianne Adalia', '15 acacia st\nBarangay Vi (Pob.), Mercedes\nCamarines Norte, 4601', '15 acacia st', 'Barangay Vi (Pob.)', 'Mercedes', 'Camarines Norte', '4601'),
(36, 'Jairel Ivan', 'Agrai', 'jairelivan', 'agraojai@gmail.com', '$2y$10$O8iGRsYec1Lz36PXjxu9OeWka/Is8s/6N3reF3tBjzkUhvlDx4huu', 1, NULL, '', '09635377925', NULL, 'blk 9 lot 19 gladiola street\nBarangay 9 (Pob.), Batangas City\nBatangas, 4200', '2026-09-14 08:19:41', 'Jairel Ivan Agrai', 'blk 9 lot 19 gladiola street\nBarangay 9 (Pob.), Batangas City\nBatangas, 4200', 'blk 9 lot 19 gladiola street', 'Barangay 9 (Pob.)', 'Batangas City', 'Batangas', '4200'),
(37, 'Joaquin', 'Bandalan', 'Wacky', 'joaquinbandalan1@gmail.com', '$2y$10$edZGnzY7edt3C4.OkkMC.uuWh/WdebLVsyJ/Eyl7w8xpUWggEkmDO', 1, NULL, '', '09627805635', NULL, 'M. H del pilar st\nLaram, San Pedro City\nLaguna, 4023', '2026-09-14 08:24:41', 'Joaquin Bandalan', 'M. H del pilar st\nLaram, San Pedro City\nLaguna, 4023', 'M. H del pilar st', 'Laram', 'San Pedro City', 'Laguna', '4023'),
(38, 'Karylle', 'Verdadero', 'yverr', 'verdaderkarylle@gmail.com', '$2y$10$MqatdMdMBhK82NiVDejR1u3ed2.BVfcdA7UoVC0Yu2CtaSUgXdyy2', 1, NULL, '', '09565288242', NULL, '123 Lalalala\nLanggam, San Pedro City\nLaguna, 4023', '2026-09-14 08:58:08', 'hello', '123 Lalalala\nLanggam, San Pedro City\nLaguna, 4023', '123 Lalalala', 'Langgam', 'San Pedro City', 'Laguna', '4023'),
(39, 'Carl', 'Maravilla', 'OWEN', 'carlowenmaravilla@gmail.com', '$2y$10$/2BO3OPBmhxo.X8NLGel5ujuiDL1T8jpmcITvgPcPIx5ODWQlsdoa', 1, NULL, '', '09307253968', NULL, 'Building 2 Unit 1\nTunasan, City Of Muntinlupa\nMetro Manila, 1770', '2026-09-14 08:59:03', 'Carl Maravilla', 'Building 2 Unit 1\nTunasan, City Of Muntinlupa\nMetro Manila, 1770', 'Building 2 Unit 1', 'Tunasan', 'City Of Muntinlupa', 'Metro Manila', '1770'),
(40, 'Krystal', 'D', 'crystaldomingo', 'crystaljoydomingo619@gmail.com', '$2y$10$VLswJ6JmhFXg9nZqajA8euynAitj8ExSYczamJnN4PVnGgVwhUvEe', 1, NULL, '', '09965563245', NULL, NULL, '2026-09-14 13:43:44', 'Krystal D', NULL, NULL, NULL, NULL, NULL, NULL),
(41, 'Roilie', 'Oracion', 'xyriri', 'oracionroilie@gmail.com', '$2y$10$PN9m.R9PwrssqaQ1MKaLOOExzSW7QBHlGjvFzGs5Bn9T2W7kWJjEa', 1, NULL, '', '09762670142', NULL, 'kuya silver kaliwa po\nPilar, City Of Las Piñas\nMetro Manila, 1740', '2026-09-14 14:12:18', 'ROILIE ORACION', 'kuya silver kaliwa po\nPilar, City Of Las Piñas\nMetro Manila, 1740', 'kuya silver kaliwa po', 'Pilar', 'City Of Las Piñas', 'Metro Manila', '1740'),
(42, 'rovic', 'gamba', 'rovicpogi123', 'kokaymahal@gmail.com', '$2y$10$KSktXWSqTTU2yM/sbs6v5eAA2hHwJvvhO9wMuq5WDst8HJNpNcOe2', 1, NULL, '', '09664112939', NULL, 'secret street\nAlmanza Uno, City Of Las Piñas\nMetro Manila, 1740', '2026-09-14 14:49:56', 'rovic gamba', 'secret street\nAlmanza Uno, City Of Las Piñas\nMetro Manila, 1740', 'secret street', 'Almanza Uno', 'City Of Las Piñas', 'Metro Manila', '1740'),
(43, 'Cataleya', 'Vee', 'Cataleyugh', 'cataleyugh@gmail.com', '$2y$10$p5oZfWEO5wz7IpoqZbHGnO1A2B4C4Vboemgk6rbuE88pTY7u8chpe', 1, NULL, '', '09982341662', NULL, NULL, '2026-09-14 23:29:26', 'Cataleya Vee', NULL, NULL, NULL, NULL, NULL, NULL),
(44, 'Rovic', 'Pogi', 'pogirovic', 'nu2881617@gmail.com', '$2y$10$8xABx/dg.KYhVg4sDMOqKevkmoC4QdnudSA2wHSWqOmhHKipOtTca', 1, NULL, '', '09123456789', NULL, '12 tangke kila rovic to\nPilar, City Of Las Piñas\nMetro Manila, 1740', '2026-09-15 02:09:32', 'Rovic Pogi', '12 tangke kila rovic to\nPilar, City Of Las Piñas\nMetro Manila, 1740', '12 tangke kila rovic to', 'Pilar', 'City Of Las Piñas', 'Metro Manila', '1740'),
(45, 'Kirk', 'Reyes', 'reyeskirk', 'reyeskirk24@gmail.com', '$2y$10$89q90KYwD6oTWU4OizngaeWj35oxn0QcUWkZDWDtHaXdJ0pZ1GXQK', 1, NULL, '', '09275770476', NULL, NULL, '2026-09-15 03:10:39', 'Kirk Reyes', NULL, NULL, NULL, NULL, NULL, NULL),
(46, 'Vernalyn', 'Cenardo', 'verna123', 'abelobis383@gmail.com', '$2y$10$85xGa3DuBp6dijDX452t2OzpioivoOCPhEfqepvvpMq6hCoUKYTia', 1, NULL, '', '09563904513', NULL, 'Blk 1 Lot 22\nTunasan, City Of Muntinlupa\nMetro Manila, 1770', '2026-09-15 05:22:36', 'Vernalyn Cenardo', 'Blk 1 Lot 22\nTunasan, City Of Muntinlupa\nMetro Manila, 1770', 'Blk 1 Lot 22', 'Tunasan', 'City Of Muntinlupa', 'Metro Manila', '1770'),
(47, 'Kate', 'Gelig', 'katenicole', 'katenicolegelig23@gmail.com', '$2y$10$ggggNR9EhD5ar1aE0ZQZ4Ou8oEosFZQLw4.UV1UjfGXYu/IHnbuSG', 1, NULL, '', '09053456179', NULL, NULL, '2026-09-15 06:57:04', 'Kate Gelig', NULL, NULL, NULL, NULL, NULL, NULL),
(48, 'Pierre Benedict', 'De Castro', 'Nedi0116', 'pyerdecastro@gmail.com', '$2y$10$3glUZLh1Sq08fhUDPiu3S.NdkSUClYb0lCRkyv6twttp48gieQmna', 1, NULL, '', '09569129989', NULL, 'BLK 4 LOT 2 Taurus St\nAlmanza Uno, City Of Las Piñas\nMetro Manila, 1740', '2026-09-15 16:26:19', 'Pierre Benedict De Castro', 'BLK 4 LOT 2 Taurus St\nAlmanza Uno, City Of Las Piñas\nMetro Manila, 1740', 'BLK 4 LOT 2 Taurus St', 'Almanza Uno', 'City Of Las Piñas', 'Metro Manila', '1740'),
(49, 'Xy', 'Matiga', 'Xy', 'xyryllematiga@gmail.com', '$2y$10$ChTPsyabTAoggywtGbua/OI9gHEJ6ThFaYKwIQUaNCXQvGf90o.Sa', 1, NULL, '', '09826351683', NULL, NULL, '2026-09-19 03:01:51', 'Xy Matiga', NULL, NULL, NULL, NULL, NULL, NULL),
(50, 'Benson James', 'Lacambra', 'BensonFaiyaz', 'bensonjames1121@gmail.com', '$2y$10$f2CCnzQIYca22dt0LxKTv.ecHMSZET0/EUBCv0ph51D97b/opSL8G', 1, NULL, '', '09386300921', NULL, NULL, '2026-09-19 05:31:15', 'Benson James Lacambra', NULL, NULL, NULL, NULL, NULL, NULL),
(51, 'Daniel', 'red', 'daniel', 'danielred302004@gmail.com', '$2y$10$5IsKkNDMfrUPGFvdKDqULuurUKuDpljuPK.fizMdKal2EWg02ymEu', 1, NULL, '', '09999999999', NULL, NULL, '2026-09-19 05:36:11', 'Daniel red', NULL, NULL, NULL, NULL, NULL, NULL),
(52, 'Gavin', 'Peñaranda', 'RedFox', 'gavin.pen111@gmail.com', '$2y$10$hPcyPKReLNH2sU1cCHS25OgdNCRT7tech8W8YgnPobzYdD5PLp9PO', 1, NULL, '', '09563461814', NULL, NULL, '2026-09-19 05:39:14', 'Gavin Peñaranda', NULL, NULL, NULL, NULL, NULL, NULL),
(53, 'Jhiro', 'Dela Cruz', 'Jhi', 'jhiro10.jdc@gmail.com', '$2y$10$NI6GyhGUfMqyZvnifIkREuXzUegDwnr2BB7V2ufiFFVkMZoMCJxfi', 1, NULL, '', '09459203519', NULL, NULL, '2026-09-19 05:40:05', 'Jhiro Dela Cruz', NULL, NULL, NULL, NULL, NULL, NULL),
(54, 'Hahshhshsh', 'Hahshhshs', 'Haha', 'ares167943@gmail.COM', '$2y$10$DIEsGEgBUfMni7jEXPLsu.bmilK2CuegbYzbY70wH0AybmgiFDKSO', 1, NULL, '', '09262968939', NULL, 'jlkhkhkj\nSanta Cruz, Dagohoy\nBohol, 6346', '2026-09-19 05:44:31', 'Hahshhshsh Hahshhshs', 'jlkhkhkj\nSanta Cruz, Dagohoy\nBohol, 6346', 'jlkhkhkj', 'Santa Cruz', 'Dagohoy', 'Bohol', '6346'),
(55, 'Rachelle', 'Lucban', 'rclucban', 'rclucban05@gmail.com', '$2y$10$YAdkb6vwjw5jER.Wnh5LSuOicriabR2X.iSsZCcADTgnCjqY19R1S', 1, NULL, '', '09171671868', NULL, 'B5 L29 Jasmin St\nPutatan, City Of Muntinlupa\nMetro Manila, 1770', '2026-09-19 08:07:29', 'Rachelle Lucban', 'B5 L29 Jasmin St\nPutatan, City Of Muntinlupa\nMetro Manila, 1770', 'B5 L29 Jasmin St', 'Putatan', 'City Of Muntinlupa', 'Metro Manila', '1770'),
(56, 'Hahaha', 'Hhahah', 'Juan', 'jblobrico02@gmail.com', '$2y$10$ThVhKMFKkJXk55.keRRPEuxvN0fnLkHNejMA6x8a.JHcCoEVSLqR.', 1, NULL, '', '09263554066', NULL, NULL, '2026-09-19 08:11:09', 'Hahaha Hhahah', NULL, NULL, NULL, NULL, NULL, NULL),
(57, 'Bianca', 'Guirre', 'bian', 'camilleguirre49@gmail.com', '$2y$10$a3TpiGJjcPbccJGE0ntB7u1cjr3GumzZeXPm.Cn8buV64kBE2lSzi', 1, NULL, '', '09672239335', NULL, 'HAHAFM HEF1 JG2FV\nPilar, City Of Las Piñas\nMetro Manila, 1740', '2026-09-19 11:35:09', 'Bianca Guirre', 'HAHAFM HEF1 JG2FV\nPilar, City Of Las Piñas\nMetro Manila, 1740', 'HAHAFM HEF1 JG2FV', 'Pilar', 'City Of Las Piñas', 'Metro Manila', '1740'),
(58, 'Dre', 'Victoria', 'drepogi', 'andrevictoria829@gmail.com', '$2y$10$iQvg85QQmwtDQJCS4aG63.7DR3aAlmrOHtyMMPschsK42pbMP7V26', 1, NULL, '', '09215291588', NULL, 'fsafas\nSan Dionisio, City Of Parañaque\nMetro Manila, 1700', '2026-09-20 10:52:23', 'Dre Victoria', 'fsafas\nSan Dionisio, City Of Parañaque\nMetro Manila, 1700', 'fsafas', 'San Dionisio', 'City Of Parañaque', 'Metro Manila', '1700');

-- --------------------------------------------------------

--
-- Table structure for table `customer_addresses`
--

CREATE TABLE `customer_addresses` (
  `Address_ID` int(11) NOT NULL,
  `Customer_ID` int(11) NOT NULL,
  `Label` enum('Home','Work','Other') NOT NULL DEFAULT 'Home',
  `Contact_Number` varchar(20) DEFAULT NULL,
  `Address_Street` varchar(255) DEFAULT NULL,
  `Address_Barangay` varchar(255) DEFAULT NULL,
  `Address_City` varchar(255) DEFAULT NULL,
  `Address_Province` varchar(255) DEFAULT NULL,
  `Address_Postal` varchar(50) DEFAULT NULL,
  `Full_Address` text DEFAULT NULL,
  `Is_Default` tinyint(1) NOT NULL DEFAULT 0,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `customer_addresses`
--

INSERT INTO `customer_addresses` (`Address_ID`, `Customer_ID`, `Label`, `Contact_Number`, `Address_Street`, `Address_Barangay`, `Address_City`, `Address_Province`, `Address_Postal`, `Full_Address`, `Is_Default`, `Created_At`) VALUES
(14, 16, 'Home', '', 'Blk 1 Lot 22', 'Buli', 'City Of Muntinlupa', 'Metro Manila', '1770', 'Blk 1 Lot 22\nBuli, City Of Muntinlupa\nMetro Manila, 1770', 1, '2026-09-07 15:19:53'),
(15, 17, 'Home', '', 'Blk 12 Lot 9', 'Pamplona Dos', 'City Of Las Piñas', 'Metro Manila', '1740', 'Blk 12 Lot 9\nPamplona Dos, City Of Las Piñas\nMetro Manila, 1740', 1, '2026-09-08 07:31:23'),
(16, 18, 'Home', '', 'Saint Anthony street', 'Pilar', 'City Of Las Piñas', 'Metro Manila', '1740', 'Saint Anthony street\nPilar, City Of Las Piñas\nMetro Manila, 1740', 1, '2026-09-08 08:57:46'),
(17, 19, 'Home', '', '2807 West Magnolia Boulevard', 'Bayanan', 'City Of Muntinlupa', 'Metro Manila', '1770', '2807 West Magnolia Boulevard\nBayanan, City Of Muntinlupa\nMetro Manila, 1770', 0, '2026-09-10 04:26:18'),
(18, 20, 'Home', '', 'Blk 9 Lot 5', 'Elias Aldana', 'City Of Las Piñas', 'Metro Manila', '1740', 'Blk 9 Lot 5\nElias Aldana, City Of Las Piñas\nMetro Manila, 1740', 1, '2026-09-14 02:15:02'),
(19, 21, 'Home', '', 'Lot 2, Block 4 Padilla Street', 'Poblacion', 'City Of Muntinlupa', 'Metro Manila', '1770', 'Lot 2, Block 4 Padilla Street\nPoblacion, City Of Muntinlupa\nMetro Manila, 1770', 1, '2026-09-14 04:31:16'),
(20, 22, 'Home', '', 'blk10 lot 7a', 'Buswang New', 'Kalibo', 'Aklan', '5600', 'blk10 lot 7a\nBuswang New, Kalibo\nAklan, 5600', 1, '2026-09-14 06:25:47'),
(21, 23, 'Home', '', 'blk 14 lot 7', 'Tunasan', 'City Of Muntinlupa', 'Metro Manila', '1770', 'blk 14 lot 7\nTunasan, City Of Muntinlupa\nMetro Manila, 1770', 1, '2026-09-14 06:31:03'),
(22, 25, 'Work', '', 'Hah', 'Libtec', 'Dolores', 'Abra', '2801', 'Hah\nLibtec, Dolores\nAbra, 2801', 1, '2026-09-14 06:47:18'),
(23, 26, 'Home', '', 'Test', 'Binogsacan Lower', 'Guinobatan', 'Albay', '4503', 'Test\nBinogsacan Lower, Guinobatan\nAlbay, 4503', 1, '2026-09-14 06:47:53'),
(24, 24, 'Work', '', '324', 'San Vicente', 'San Pedro City', 'Laguna', '4023', '324\nSan Vicente, San Pedro City\nLaguna, 4023', 1, '2026-09-14 06:53:37'),
(25, 27, 'Work', '', '11', 'Calutit', 'Bontoc', 'Mountain Province', '2616', '11\nCalutit, Bontoc\nMountain Province, 2616', 1, '2026-09-14 06:58:39'),
(26, 29, 'Home', '', '647 - A Narra Road Bayan-Bayanan', 'San Vicente', 'San Pedro City', 'Laguna', '4023', '647 - A Narra Road Bayan-Bayanan\nSan Vicente, San Pedro City\nLaguna, 4023', 1, '2026-09-14 07:13:36'),
(27, 30, 'Home', '', 'Arandia Street', 'Tunasan', 'City Of Muntinlupa', 'Metro Manila', '1770', 'Arandia Street\nTunasan, City Of Muntinlupa\nMetro Manila, 1770', 1, '2026-09-14 07:26:40'),
(28, 31, 'Home', '', 'Patdu Compound,', 'Putatan', 'City Of Muntinlupa', 'Metro Manila', '1770', 'Patdu Compound,\nPutatan, City Of Muntinlupa\nMetro Manila, 1770', 1, '2026-09-14 07:27:27'),
(29, 33, 'Home', '', 'summitville subdivision, gonzales compound', 'Putatan', 'City Of Muntinlupa', 'Metro Manila', '1770', 'summitville subdivision, gonzales compound\nPutatan, City Of Muntinlupa\nMetro Manila, 1770', 1, '2026-09-14 07:52:33'),
(30, 34, 'Home', '', '11st', 'Salagao', 'Ivana', 'Batanes', '3902', '11st\nSalagao, Ivana\nBatanes, 3902', 1, '2026-09-14 07:54:07'),
(31, 35, 'Home', '', '15 acacia st', 'Barangay Vi (Pob.)', 'Mercedes', 'Camarines Norte', '4601', '15 acacia st\nBarangay Vi (Pob.), Mercedes\nCamarines Norte, 4601', 1, '2026-09-14 07:57:12'),
(32, 36, 'Home', '', 'blk 9 lot 19 gladiola street', 'Barangay 9 (Pob.)', 'Batangas City', 'Batangas', '4200', 'blk 9 lot 19 gladiola street\nBarangay 9 (Pob.), Batangas City\nBatangas, 4200', 1, '2026-09-14 08:21:07'),
(33, 37, 'Home', '', 'M. H del pilar st', 'Laram', 'San Pedro City', 'Laguna', '4023', 'M. H del pilar st\nLaram, San Pedro City\nLaguna, 4023', 1, '2026-09-14 08:25:51'),
(34, 38, 'Home', '', '123 Lalalala', 'Langgam', 'San Pedro City', 'Laguna', '4023', '123 Lalalala\nLanggam, San Pedro City\nLaguna, 4023', 1, '2026-09-14 08:59:30'),
(35, 39, 'Home', '', 'Building 2 Unit 1', 'Tunasan', 'City Of Muntinlupa', 'Metro Manila', '1770', 'Building 2 Unit 1\nTunasan, City Of Muntinlupa\nMetro Manila, 1770', 1, '2026-09-14 09:02:40'),
(36, 41, 'Home', '', 'kuya silver kaliwa po', 'Pilar', 'City Of Las Piñas', 'Metro Manila', '1740', 'kuya silver kaliwa po\nPilar, City Of Las Piñas\nMetro Manila, 1740', 1, '2026-09-14 14:16:44'),
(37, 42, 'Home', '', 'secret street', 'Almanza Uno', 'City Of Las Piñas', 'Metro Manila', '1740', 'secret street\nAlmanza Uno, City Of Las Piñas\nMetro Manila, 1740', 1, '2026-09-14 14:52:30'),
(38, 16, 'Home', '', 'Blk 4 Lot 8', 'Nungulunan', 'Hungduan', 'Ifugao', '3603', 'Blk 4 Lot 8\nNungulunan, Hungduan\nIfugao, 3603', 0, '2026-09-14 16:30:36'),
(40, 16, 'Home', '', 'Blk 6 Lot 8', 'Baubo', 'Maria Aurora', 'Aurora', '3202', 'Blk 6 Lot 8\nBaubo, Maria Aurora\nAurora, 3202', 0, '2026-09-14 16:58:15'),
(41, 44, 'Home', '', '12 tangke kila rovic to', 'Pilar', 'City Of Las Piñas', 'Metro Manila', '1740', '12 tangke kila rovic to\nPilar, City Of Las Piñas\nMetro Manila, 1740', 1, '2026-09-15 02:11:11'),
(42, 46, 'Home', '', 'Blk 1 Lot 22', 'Tunasan', 'City Of Muntinlupa', 'Metro Manila', '1770', 'Blk 1 Lot 22\nTunasan, City Of Muntinlupa\nMetro Manila, 1770', 1, '2026-09-15 05:23:02'),
(43, 48, 'Home', '', 'BLK 4 LOT 2 Taurus St', 'Almanza Uno', 'City Of Las Piñas', 'Metro Manila', '1740', 'BLK 4 LOT 2 Taurus St\nAlmanza Uno, City Of Las Piñas\nMetro Manila, 1740', 1, '2026-09-15 16:27:50'),
(44, 19, 'Home', '', 'Blk 1 Lot 22', 'Sucat', 'City Of Muntinlupa', 'Metro Manila', '1770', 'Blk 1 Lot 22\nSucat, City Of Muntinlupa\nMetro Manila, 1770', 1, '2026-09-19 06:57:23'),
(45, 55, 'Home', '', 'B5 L29 Jasmin St', 'Putatan', 'City Of Muntinlupa', 'Metro Manila', '1770', 'B5 L29 Jasmin St\nPutatan, City Of Muntinlupa\nMetro Manila, 1770', 1, '2026-09-19 08:15:31'),
(47, 54, 'Home', '', 'jlkhkhkj', 'Santa Cruz', 'Dagohoy', 'Bohol', '6346', 'jlkhkhkj\nSanta Cruz, Dagohoy\nBohol, 6346', 1, '2026-09-19 08:28:09'),
(48, 57, 'Home', '', 'HAHAFM HEF1 JG2FV', 'Pilar', 'City Of Las Piñas', 'Metro Manila', '1740', 'HAHAFM HEF1 JG2FV\nPilar, City Of Las Piñas\nMetro Manila, 1740', 1, '2026-09-19 12:20:45'),
(49, 58, 'Home', '', 'fsafas', 'San Dionisio', 'City Of Parañaque', 'Metro Manila', '1700', 'fsafas\nSan Dionisio, City Of Parañaque\nMetro Manila, 1700', 1, '2026-09-20 11:25:33'),
(50, 17, 'Home', '', 'Blk 4 Lot 9', 'San Rafael (Idiang)', 'Itbayat', 'Batanes', '3905', 'Blk 4 Lot 9\nSan Rafael (Idiang), Itbayat\nBatanes, 3905', 0, '2026-09-22 10:02:34'),
(51, 17, 'Home', '', 'Blk 1 Lot 8', 'Tadiangan', 'Tuba', 'Benguet', '2603', 'Blk 1 Lot 8\nTadiangan, Tuba\nBenguet, 2603', 0, '2026-09-22 10:02:52'),
(52, 17, 'Home', '', 'Blk 1 Lot 9', 'Pilar', 'City Of Las Piñas', 'Metro Manila', '1740', 'Blk 1 Lot 9\nPilar, City Of Las Piñas\nMetro Manila, 1740', 0, '2026-09-22 10:21:25');

-- --------------------------------------------------------

--
-- Table structure for table `customer_cart`
--

CREATE TABLE `customer_cart` (
  `Cart_ID` int(11) NOT NULL,
  `Customer_ID` int(11) NOT NULL,
  `Product_ID` int(11) NOT NULL,
  `Variant_ID` int(11) DEFAULT NULL,
  `Qty` int(11) NOT NULL DEFAULT 1,
  `Created_At` datetime DEFAULT current_timestamp(),
  `Updated_At` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `customer_cart`
--

INSERT INTO `customer_cart` (`Cart_ID`, `Customer_ID`, `Product_ID`, `Variant_ID`, `Qty`, `Created_At`, `Updated_At`) VALUES
(30, 45, 19, 22, 1, '2026-09-15 11:29:46', '2026-09-15 11:29:46'),
(31, 45, 15, 17, 1, '2026-09-15 11:29:46', '2026-09-15 11:29:46'),
(32, 45, 16, 19, 1, '2026-09-15 11:29:46', '2026-09-15 11:29:46'),
(91, 50, 12, 18, 1, '2026-09-19 13:31:48', '2026-09-19 13:31:48'),
(100, 52, 16, 19, 1, '2026-09-19 13:44:44', '2026-09-19 13:44:44'),
(140, 51, 11, 12, 2, '2026-09-19 14:15:20', '2026-09-19 14:15:20'),
(141, 51, 16, 19, 2, '2026-09-19 14:15:20', '2026-09-19 14:15:20'),
(871, 58, 15, 17, 1, '2026-09-20 19:23:48', '2026-09-20 19:23:48'),
(889, 54, 19, 22, 3, '2026-09-21 15:24:38', '2026-09-21 15:24:38'),
(890, 54, 11, 12, 9, '2026-09-21 15:24:38', '2026-09-21 15:24:38'),
(891, 54, 10, 11, 10, '2026-09-21 15:24:38', '2026-09-21 15:24:38'),
(892, 54, 14, 24, 9, '2026-09-21 15:24:38', '2026-09-21 15:24:38'),
(893, 54, 16, 19, 2, '2026-09-21 15:24:38', '2026-09-21 15:24:38'),
(894, 54, 14, 15, 3, '2026-09-21 15:24:38', '2026-09-21 15:24:38'),
(895, 54, 15, 16, 1, '2026-09-21 15:24:38', '2026-09-21 15:24:38'),
(896, 54, 15, 17, 1, '2026-09-21 15:24:38', '2026-09-21 15:24:38'),
(897, 54, 13, 14, 3, '2026-09-21 15:24:38', '2026-09-21 15:24:38'),
(898, 54, 8, 9, 1, '2026-09-21 15:24:38', '2026-09-21 15:24:38'),
(899, 54, 8, 20, 1, '2026-09-21 15:24:38', '2026-09-21 15:24:38'),
(913, 17, 12, 13, 1, '2026-09-23 16:55:47', '2026-09-23 16:55:47'),
(915, 16, 15, 17, 2, '2026-09-26 10:07:46', '2026-09-26 10:07:46'),
(928, 19, 7, 8, 2, '2026-09-28 02:56:28', '2026-09-28 02:56:28'),
(929, 19, 16, 19, 1, '2026-09-28 02:56:28', '2026-09-28 02:56:28'),
(930, 19, 12, 13, 2, '2026-09-28 02:56:28', '2026-09-28 02:56:28'),
(931, 19, 13, 14, 3, '2026-09-28 02:56:28', '2026-09-28 02:56:28'),
(932, 19, 9, 10, 4, '2026-09-28 02:56:28', '2026-09-28 02:56:28'),
(933, 19, 15, 17, 1, '2026-09-28 02:56:28', '2026-09-28 02:56:28');

-- --------------------------------------------------------

--
-- Table structure for table `customer_orders`
--

CREATE TABLE `customer_orders` (
  `Order_ID` int(11) NOT NULL,
  `Customer_ID` int(11) NOT NULL,
  `Total_Amount` decimal(12,2) NOT NULL,
  `Status` varchar(50) DEFAULT 'PENDING',
  `Created_At` datetime DEFAULT current_timestamp(),
  `Payment_Method` varchar(50) DEFAULT NULL,
  `Proof_Of_Payment` varchar(255) DEFAULT NULL,
  `Delivery_Name` varchar(200) DEFAULT NULL,
  `Delivery_Phone` varchar(50) DEFAULT NULL,
  `Delivery_Address` text DEFAULT NULL,
  `Transaction_Number` varchar(50) DEFAULT NULL,
  `Order_Source` varchar(100) DEFAULT NULL,
  `Shipping_Fee` decimal(10,2) DEFAULT 0.00,
  `Points_Redeemed` int(11) DEFAULT 0,
  `Delivered_At` datetime DEFAULT NULL,
  `Handled_By` int(11) DEFAULT NULL,
  `Handled_Date` timestamp NULL DEFAULT NULL,
  `Out_For_Delivery_Email_Sent` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `customer_orders`
--

INSERT INTO `customer_orders` (`Order_ID`, `Customer_ID`, `Total_Amount`, `Status`, `Created_At`, `Payment_Method`, `Proof_Of_Payment`, `Delivery_Name`, `Delivery_Phone`, `Delivery_Address`, `Transaction_Number`, `Order_Source`, `Shipping_Fee`, `Points_Redeemed`, `Delivered_At`, `Handled_By`, `Handled_Date`, `Out_For_Delivery_Email_Sent`) VALUES
(1, 19, 3800.00, 'Preparing Order', '2026-09-11 01:54:13', 'GCASH', 'uploads/payments/6aa2eec59bee9_ca44426d639d4e66b9a6e256969760d6.png', 'Francine Obis', '', '2807 West Magnolia Boulevard\nBayanan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260911-0001', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-10 17:55:52', 0),
(2, 19, 4600.00, 'Completed', '2026-09-12 11:22:41', 'GCASH', 'uploads/payments/6aa4c581547a4_3a6933d1de024d4f9c9dd27b5153a82a.png', 'Francine Obis', '', '2807 West Magnolia Boulevard\nBayanan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260912-0003', 'Customer Website', 100.00, 0, '2026-09-12 11:25:20', 8, '2026-09-12 03:25:20', 1),
(3, 19, 3800.00, 'Payment Verification', '2026-09-14 00:04:44', 'GCASH', 'uploads/payments/6aa6c99c04d22_ca44426d639d4e66b9a6e256969760d6.png', 'Francine Obis', '', '2807 West Magnolia Boulevard\nBayanan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260914-0004', 'Customer Website', 0.00, 0, NULL, NULL, NULL, 0),
(4, 20, 4600.00, 'Payment Verification', '2026-09-14 10:16:07', 'GCASH', 'uploads/payments/6aa758e7ebf81_IMG0607.jpeg', 'Juan Dela Cruz', '', 'Blk 9 Lot 5\nElias Aldana, City Of Las Piñas\nMetro Manila, 1740', 'TRANS-20260914-0005', 'Customer Website', 0.00, 0, NULL, NULL, NULL, 0),
(5, 21, 4600.00, 'Payment Verification', '2026-09-14 12:31:58', 'GCASH', 'uploads/payments/6aa778bed18f2_inbound7145724710782341754.jpg', 'Kathryn Bernagul', '', 'Lot 2, Block 4 Padilla Street\nPoblacion, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260914-0006', 'Customer Website', 0.00, 0, NULL, NULL, NULL, 0),
(6, 19, 2000.00, 'Payment Verification', '2026-09-14 14:26:17', 'GCASH', 'uploads/payments/6aa7938999f35_inbound1054814871932763234.jpg', 'Francine Obis', '', '2807 West Magnolia Boulevard\nBayanan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260914-0007', 'Customer Website', 0.00, 0, NULL, NULL, NULL, 0),
(7, 23, 5300.00, 'Delivered', '2026-09-14 14:33:03', 'GCASH', 'uploads/payments/6aa7951fecd3e_IMG5258.jpeg', 'Kc Martin', '', 'blk 14 lot 7\nTunasan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260914-0008', 'Customer Website', 120.00, 0, '2026-09-14 21:58:15', 8, '2026-09-14 13:58:15', 1),
(8, 25, 4795.00, 'Completed', '2026-09-14 14:48:16', 'GCASH', 'uploads/payments/6aa798b0d41ed_inbound6468934645910817685.jpg', 'juan Dela cruz', '', 'Hah\nLibtec, Dolores\nAbra, 2801', 'TRANS-20260914-0009', 'Customer Website', 120.00, 0, '2026-09-14 14:50:29', 8, '2026-09-14 06:50:29', 1),
(9, 25, 52745.00, 'CANCELLED', '2026-09-14 14:54:11', 'GCASH', 'uploads/payments/6aa79a137d91e_inbound7947104458301199941.jpg', 'juan Dela cruz', '', 'Hah\nLibtec, Dolores\nAbra, 2801', 'TRANS-20260914-0010', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-14 14:21:53', 0),
(10, 27, 3800.00, 'CANCELLED', '2026-09-14 14:59:32', 'GCASH', 'uploads/payments/6aa79b5422b7f_321240.jpg', 'Ronnel Vicente', '', '11\nSan Antonio, City Of Parañaque\nMetro Manila, 1700', 'TRANS-20260914-0011', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-14 14:20:51', 0),
(11, 29, 4600.00, 'Preparing Order', '2026-09-14 15:14:24', 'GCASH', 'uploads/payments/6aa79ed0b586a_1000043250.jpg', 'Christian Gragida', '', '647 - A Narra Road Bayan-Bayanan\nSan Vicente, San Pedro City\nLaguna, 4023', 'TRANS-20260914-0012', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-14 07:15:32', 0),
(12, 31, 7600.00, 'Delivered', '2026-09-14 15:28:31', 'GCASH', 'uploads/payments/6aa7a21fd39ef_inbound5561088200198142899.jpg', 'Marielle Joyce Cuello', '', 'Patdu Compound,\nPutatan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260914-0013', 'Customer Website', 120.00, 0, '2026-09-14 15:32:15', 8, '2026-09-14 07:32:15', 1),
(13, 30, 7600.00, 'Delivered', '2026-09-14 15:29:42', 'GCASH', 'uploads/payments/6aa7a266bf3c0_IMG0559.jpeg', 'Alexine Comia', '', 'Arandia Street\nTunasan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260914-0014', 'Customer Website', 120.00, 0, '2026-09-14 15:32:11', 8, '2026-09-14 07:32:11', 1),
(14, 33, 8590.00, 'Preparing Order', '2026-09-14 15:53:15', 'GCASH', 'uploads/payments/6aa7a7eb95986_IMG0847.jpeg', 'John Gabriel Galang', '', 'summitville subdivision, gonzales compound\nPutatan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260914-0015', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-14 07:53:43', 0),
(15, 34, 4295.00, 'Preparing to Ship', '2026-09-14 15:55:36', 'GCASH', 'uploads/payments/6aa7a87801732_inbound2909763116641373260.jpg', 'John Kyle Agad', '', '11st\nSalagao, Ivana\nBatanes, 3902', 'TRANS-20260914-0016', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-14 07:56:18', 0),
(16, 35, 2600.00, 'CANCELLED', '2026-09-14 15:57:33', 'GCASH', 'uploads/payments/6aa7a8ed0d857_71ffca09b8784daba5ca110617b19c841all5588.jpg', 'Arianne Adalia', '', '15 acacia st\nBarangay Vi (Pob.), Mercedes\nCamarines Norte, 4601', 'TRANS-20260914-0017', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-14 13:37:52', 0),
(17, 36, 4295.00, 'Preparing to Ship', '2026-09-14 16:22:10', 'GCASH', 'uploads/payments/6aa7aeb25702f_inbound6999543311961403527.jpg', 'Jairel Ivan Agrai', '', 'blk 9 lot 19 gladiola street\nBarangay 9 (Pob.), Batangas City\nBatangas, 4200', 'TRANS-20260914-0018', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-14 08:22:42', 0),
(18, 37, 8895.00, 'Preparing Order', '2026-09-14 16:26:22', 'GCASH', 'uploads/payments/6aa7afaed1c5d_71ffca09b8784daba5ca110617b19c841all5580.jpg', 'Joaquin Bandalan', '', 'M. H del pilar st\nLaram, San Pedro City\nLaguna, 4023', 'TRANS-20260914-0019', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-14 08:27:01', 0),
(19, 38, 2600.00, 'Delivered', '2026-09-14 17:00:58', 'GCASH', 'uploads/payments/6aa7b7ca780a8_IMG0863.jpeg', 'Karylle Verdadero', '', '123 Lalalala\nLanggam, San Pedro City\nLaguna, 4023', 'TRANS-20260914-0020', 'Customer Website', 80.00, 0, '2026-09-14 17:07:43', 8, '2026-09-14 09:07:43', 1),
(20, 39, 4295.00, 'Delivered', '2026-09-14 17:03:22', 'GCASH', 'uploads/payments/6aa7b85a900f2_71ffca09b8784daba5ca110617b19c841all5580.jpg', 'Carl Maravilla', '', 'Building 2 Unit 1\nTunasan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260914-0021', 'Customer Website', 120.00, 0, '2026-09-14 17:06:55', 8, '2026-09-14 09:06:55', 1),
(21, 41, 2000.00, 'Preparing Order', '2026-09-14 22:23:47', 'GCASH', 'uploads/payments/6aa80373d04d8_inbound5034717585941571518.png', 'ROILIE ORACION', '', 'kuya silver kaliwa po\nPilar, City Of Las Piñas\nMetro Manila, 1740', 'TRANS-20260914-0022', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-14 14:24:20', 0),
(22, 19, 9590.00, 'CANCELLED', '2026-09-14 22:39:51', 'GCASH', 'uploads/payments/6aa80737d3a64_71ffca09b8784daba5ca110617b19c841all5588.jpg', 'Francine Obis', '', '2807 West Magnolia Boulevard\nBayanan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260914-0023', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-14 14:40:18', 0),
(23, 42, 3800.00, 'Preparing Order', '2026-09-14 23:01:21', 'GCASH', 'uploads/payments/6aa80c4118ece_inbound5850463703276138561.jpg', 'rovic gamba', '', 'secret street\nAlmanza Uno, City Of Las Piñas\nMetro Manila, 1740', 'TRANS-20260914-0024', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-14 15:02:04', 0),
(24, 19, 4795.00, 'Payment Verification', '2026-09-15 00:04:11', 'GCASH', 'uploads/payments/6aa81afba5b9c_71ffca09b8784daba5ca110617b19c841all5588.jpg', 'Francine Obis', '', '2807 West Magnolia Boulevard\nBayanan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260915-0025', 'Customer Website', 0.00, 0, NULL, NULL, NULL, 0),
(25, 19, 8395.00, 'Preparing Order', '2026-09-15 00:15:42', 'GCASH', 'uploads/payments/6aa81daead3a6_71ffca09b8784daba5ca110617b19c841all5588.jpg', 'Francine Obis', '', '2807 West Magnolia Boulevard\nBayanan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260915-0026', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-14 16:16:17', 0),
(26, 19, 1500.00, 'Payment Verified', '2026-09-15 00:18:43', 'GCASH', 'uploads/payments/6aa81e632e806_71ffca09b8784daba5ca110617b19c841all5588.jpg', 'Francine Obis', '', '2807 West Magnolia Boulevard\nBayanan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260915-0027', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-27 18:10:55', 0),
(27, 22, 1500.00, 'Payment Verification', '2026-09-15 00:23:05', 'GCASH', 'uploads/payments/6aa81f69bce5b_20260914174059.jpg', 'Vern Cenardo', '', 'blk10 lot 7a\nBuswang New, Kalibo\nAklan, 5600', 'TRANS-20260915-0028', 'Customer Website', 0.00, 0, NULL, NULL, NULL, 0),
(28, 16, 3800.00, 'Out for Delivery', '2026-09-15 00:34:02', 'GCASH', 'uploads/payments/6aa821fadf82d_84197c871b5744be93dd25e7fee83a69.jpg', 'Xyrylle Matiga', '', 'Blk 1 Lot 22\nBuli, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260915-0029', 'Customer Website', 120.00, 0, NULL, 8, '2026-09-27 12:10:22', 1),
(29, 19, 1500.00, 'Payment Verification', '2026-09-15 00:55:02', 'GCASH', 'uploads/payments/6aa826e629cef_71ffca09b8784daba5ca110617b19c841all5588.jpg', 'Francine Obis', '', '2807 West Magnolia Boulevard\nBayanan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260915-0030', 'Customer Website', 0.00, 0, NULL, NULL, NULL, 0),
(30, 22, 1500.00, 'Payment Verification', '2026-09-15 00:57:48', 'GCASH', 'uploads/payments/6aa8278c416f1_Screenshot20260915002337SamsungInternet.jpg', 'Vern Cenardo', '', 'blk10 lot 7a\nBuswang New, Kalibo\nAklan, 5600', 'TRANS-20260915-0031', 'Customer Website', 0.00, 0, NULL, NULL, NULL, 0),
(31, 19, 3000.00, 'Payment Verification', '2026-09-15 01:04:43', 'GCASH', 'uploads/payments/6aa8292bd9c70_71ffca09b8784daba5ca110617b19c841all5588.jpg', 'Francine Obis', '', '2807 West Magnolia Boulevard\nBayanan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260915-0032', 'Customer Website', 0.00, 0, NULL, NULL, NULL, 0),
(32, 44, 3600.00, 'Payment Verification', '2026-09-15 10:15:36', 'GCASH', 'uploads/payments/6aa8aa48e6cad_8b56e450d20248b1ace7e002b0bf6e45.png', 'Rovic Pogi', '', '12 tangke kila rovic to\nPilar, City Of Las Piñas\nMetro Manila, 1740', 'TRANS-20260915-0034', 'Customer Website', 0.00, 0, NULL, NULL, NULL, 0),
(33, 44, 8595.00, 'Payment Verification', '2026-09-15 10:29:51', 'GCASH', 'uploads/payments/6aa8ad9f8ef4e_8b56e450d20248b1ace7e002b0bf6e45.png', 'Rovic Pogi', '', '12 tangke kila rovic to\nPilar, City Of Las Piñas\nMetro Manila, 1740', 'TRANS-20260915-0035', 'Customer Website', 0.00, 0, NULL, NULL, NULL, 0),
(34, 19, 4795.00, 'Preparing to Ship', '2026-09-15 10:32:27', 'GCASH', 'uploads/payments/b3a4c4c7757a5d75_limited_sale_nike_utility_powe_1729849048_273b1f6b_progressive.jpg', 'Francine Obis', '', '2807 West Magnolia Boulevard\nBayanan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260915-0036', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-15 02:47:27', 0),
(35, 46, 4600.00, 'Re-upload Proof of Payment', '2026-09-15 13:23:44', 'GCASH', 'uploads/payments/6aa8d6602d879_84197c871b5744be93dd25e7fee83a69.jpg', 'Vernalyn Cenardo', '', 'Blk 1 Lot 22\nTunasan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260915-0037', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-15 05:25:19', 0),
(36, 46, 4500.00, 'Preparing to Ship', '2026-09-15 14:31:36', 'GCASH', 'uploads/payments/6aa8e648636a7_84197c871b5744be93dd25e7fee83a69.jpg', 'Vernalyn Cenardo', '', 'Blk 1 Lot 22\nTunasan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260915-0039', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-27 12:07:03', 0),
(37, 16, 4795.00, 'Preparing Order', '2026-09-15 15:43:13', 'GCASH', 'uploads/payments/6aa8f71117ee6_84197c871b5744be93dd25e7fee83a69.jpg', 'Xyrylle Matigaa', '', 'Blk 1 Lot 22\nBuli, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260915-0040', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-15 07:43:50', 0),
(38, 16, 4600.00, 'Delivery Confirmation Pending', '2026-09-15 16:12:21', 'GCASH', 'uploads/payments/6aa8fde5a0027_84197c871b5744be93dd25e7fee83a69.jpg', 'Xyrylle Matigaa', '', 'Blk 1 Lot 22\nBuli, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260915-0041', 'Customer Website', 120.00, 0, '2026-09-18 23:11:42', 8, '2026-09-18 15:11:42', 1),
(39, 48, 7200.00, 'Preparing to Ship', '2026-09-16 00:28:26', 'GCASH', 'uploads/payments/6aa9722ad7011_images.jpg', 'Pierre Benedict De Castro', '', 'BLK 4 LOT 2 Taurus St\nAlmanza Uno, City Of Las Piñas\nMetro Manila, 1740', 'TRANS-20260916-0043', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-26 10:03:14', 0),
(40, 19, 4295.00, 'Preparing Order', '2026-09-16 11:21:22', 'GCASH', 'uploads/payments/6aaa0b3240c76_1.png', 'Francine Obis', '', '2807 West Magnolia Boulevard\nBayanan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260916-0044', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-16 03:21:45', 0),
(41, 19, 4795.00, 'Preparing to Ship', '2026-09-18 16:40:06', 'GCASH', 'uploads/payments/6aacf8e6cc75d_1.png', 'Francine Obis', '', '2807 West Magnolia Boulevard\nBayanan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260918-0045', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-26 09:55:22', 0),
(42, 19, 23975.00, 'Preparing to Ship', '2026-09-18 16:59:47', 'GCASH', 'uploads/payments/6aacfd839dabb_1.png', 'Francine Obis', '', '2807 West Magnolia Boulevard\nBayanan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260918-0046', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-26 08:21:18', 0),
(43, 22, 3000.00, 'Rider Assigned', '2026-09-19 16:03:21', 'GCASH', 'uploads/payments/6aae41c966bcc_ANCINE.jpg', 'Vern Cenardo', '', 'blk10 lot 7a\nBuswang New, Kalibo\nAklan, 5600', 'TRANS-20260919-0047', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-27 11:51:12', 0),
(44, 55, 12885.00, 'Preparing to Ship', '2026-09-19 16:16:35', 'GCASH', 'uploads/payments/6aae44e3cf816_IMG2065.jpeg', 'Rachelle Lucban', '', 'B5 L29 Jasmin St\nPutatan, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260919-0048', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-26 10:04:23', 0),
(45, 54, 72800.00, 'Preparing Order', '2026-09-19 16:31:30', 'GCASH', 'uploads/payments/6aae4862a773c_1000000488.jpg', 'Hahshhshsh Hahshhshs', '', 'jlkhkhkj\nSanta Cruz, Dagohoy\nBohol, 6346', 'TRANS-20260919-0049', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-26 07:48:21', 0),
(46, 16, 3600.00, 'Preparing Order', '2026-09-19 16:37:27', 'GCASH', 'uploads/payments/6aae49c7573e4_dummypayment.jpg', 'Xyrylle Matigaa', '', 'Blk 1 Lot 22\nBuli, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260919-0050', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-26 07:54:56', 0),
(47, 54, 19800.00, 'Preparing Order', '2026-09-19 16:42:30', 'GCASH', 'uploads/payments/6aae4af681890_1000000488.jpg', 'Hahshhshsh Hahshhshs', '', 'jlkhkhkj\nSanta Cruz, Dagohoy\nBohol, 6346', 'TRANS-20260919-0051', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-26 02:11:52', 0),
(48, 19, 2700.00, 'Preparing Order', '2026-09-19 17:46:40', 'GCASH', 'uploads/payments/376087700264f31dc2ca5bee0fa5b1c1.jpg', 'Francine Obis', '', 'Blk 1 Lot 22\nSucat, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260919-0052', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-21 16:15:48', 0),
(49, 19, 3000.00, 'Preparing Order', '2026-09-19 18:09:40', 'GCASH', 'uploads/payments/11fbe7067eb3e4f8240546819b34c0fd.jpg', 'Francine Obis', '', 'Blk 1 Lot 22\nSucat, City Of Muntinlupa\nMetro Manila, 1770', 'TRANS-20260919-0053', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-26 07:47:06', 0),
(50, 57, 3000.00, 'Preparing Order', '2026-09-19 20:21:36', 'GCASH', 'uploads/payments/760a685173214506a470d85622a63492.jpg', 'Bianca Guirre', '', 'HAHAFM HEF1 JG2FV\nPilar, City Of Las Piñas\nMetro Manila, 1740', 'TRANS-20260919-0054', 'Customer Website', 0.00, 0, NULL, 8, '2026-09-21 15:38:40', 0);

-- --------------------------------------------------------

--
-- Table structure for table `customer_order_items`
--

CREATE TABLE `customer_order_items` (
  `Item_ID` int(11) NOT NULL,
  `Order_ID` int(11) NOT NULL,
  `Product_ID` int(11) NOT NULL,
  `Variant_ID` int(11) DEFAULT NULL,
  `Quantity` int(11) NOT NULL,
  `Price` decimal(12,2) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `customer_order_items`
--

INSERT INTO `customer_order_items` (`Item_ID`, `Order_ID`, `Product_ID`, `Variant_ID`, `Quantity`, `Price`) VALUES
(1, 1, 17, 21, 1, 3800.00),
(2, 1, 6, 7, 1, 0.00),
(3, 2, 16, 19, 1, 4600.00),
(4, 2, 6, 7, 1, 0.00),
(5, 3, 17, 21, 1, 3800.00),
(6, 3, 6, 7, 1, 0.00),
(7, 4, 16, 19, 1, 4600.00),
(8, 4, 6, 7, 1, 0.00),
(9, 5, 16, 19, 1, 4600.00),
(10, 5, 6, 7, 1, 0.00),
(11, 6, 3, 3, 1, 2000.00),
(12, 6, 6, 7, 1, 0.00),
(13, 7, 17, 21, 1, 3800.00),
(14, 7, 7, 8, 2, 1500.00),
(15, 7, 6, 7, 3, 0.00),
(16, 8, 20, 23, 1, 4795.00),
(17, 9, 20, 23, 11, 4795.00),
(18, 10, 17, 21, 1, 3800.00),
(19, 11, 16, 19, 1, 4600.00),
(20, 12, 17, 21, 2, 3800.00),
(21, 13, 17, 21, 2, 3800.00),
(22, 14, 19, 22, 2, 4295.00),
(23, 15, 19, 22, 1, 4295.00),
(24, 16, 13, 14, 1, 2600.00),
(25, 17, 19, 22, 1, 4295.00),
(26, 18, 16, 19, 1, 4600.00),
(27, 18, 19, 22, 1, 4295.00),
(28, 19, 13, 14, 1, 2600.00),
(29, 20, 19, 22, 1, 4295.00),
(30, 21, 2, 2, 1, 2000.00),
(31, 22, 20, 23, 2, 4795.00),
(32, 23, 17, 21, 1, 3800.00),
(33, 24, 20, 23, 1, 4795.00),
(34, 25, 20, 23, 1, 4795.00),
(35, 25, 14, 15, 2, 3600.00),
(36, 26, 7, 8, 2, 1500.00),
(37, 27, 7, 8, 2, 1500.00),
(38, 28, 17, 21, 1, 3800.00),
(39, 29, 7, 8, 1, 1500.00),
(40, 30, 7, 8, 2, 1500.00),
(41, 31, 12, 13, 2, 3000.00),
(42, 32, 14, 15, 2, 3600.00),
(43, 33, 20, 23, 1, 4795.00),
(44, 33, 17, 21, 1, 3800.00),
(45, 34, 20, 23, 1, 4795.00),
(46, 35, 16, 19, 1, 4600.00),
(47, 36, 15, 17, 1, 4500.00),
(48, 37, 20, 23, 1, 4795.00),
(49, 38, 16, 19, 1, 4600.00),
(50, 39, 13, 14, 1, 2600.00),
(51, 39, 16, 19, 1, 4600.00),
(52, 40, 19, 22, 1, 4295.00),
(53, 41, 20, 23, 1, 4795.00),
(54, 42, 20, 23, 5, 4795.00),
(55, 43, 12, 13, 1, 3000.00),
(56, 44, 19, 22, 3, 4295.00),
(57, 45, 11, 12, 9, 1800.00),
(58, 45, 10, 11, 10, 1500.00),
(59, 45, 14, 24, 9, 3600.00),
(60, 45, 16, 19, 2, 4600.00),
(61, 46, 14, 15, 1, 3600.00),
(62, 47, 14, 15, 3, 3600.00),
(63, 47, 15, 16, 1, 4500.00),
(64, 47, 15, 17, 1, 4500.00),
(65, 48, 9, 10, 1, 2700.00),
(66, 49, 12, 13, 1, 3000.00),
(67, 50, 12, 13, 1, 3000.00);

-- --------------------------------------------------------

--
-- Table structure for table `daily_audits`
--

CREATE TABLE `daily_audits` (
  `Audit_ID` int(11) NOT NULL,
  `Audit_Date` date NOT NULL,
  `Audit_Type` enum('SOD','EOD') NOT NULL,
  `Initiated_By` int(11) NOT NULL,
  `Approved_By` int(11) DEFAULT NULL,
  `Status` enum('PENDING','APPROVED') DEFAULT 'PENDING',
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp(),
  `Updated_At` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `daily_audits`
--

INSERT INTO `daily_audits` (`Audit_ID`, `Audit_Date`, `Audit_Type`, `Initiated_By`, `Approved_By`, `Status`, `Created_At`, `Updated_At`) VALUES
(1, '2026-09-07', 'SOD', 5, NULL, 'APPROVED', '2026-09-07 14:53:45', '2026-09-07 14:53:45'),
(2, '2026-09-07', 'EOD', 5, NULL, 'APPROVED', '2026-09-07 16:07:01', '2026-09-07 16:07:01'),
(3, '2026-09-08', 'SOD', 5, NULL, 'APPROVED', '2026-09-07 16:07:08', '2026-09-07 16:07:08'),
(4, '2026-09-08', 'EOD', 5, NULL, 'APPROVED', '2026-09-08 16:01:11', '2026-09-08 16:01:11'),
(5, '2026-09-09', 'SOD', 5, NULL, 'APPROVED', '2026-09-08 16:02:00', '2026-09-08 16:02:00'),
(6, '2026-09-09', 'EOD', 5, NULL, 'APPROVED', '2026-09-09 01:32:12', '2026-09-09 01:32:12'),
(7, '2026-09-10', 'SOD', 5, NULL, 'APPROVED', '2026-09-09 16:10:14', '2026-09-09 16:10:14'),
(8, '2026-09-10', 'EOD', 5, NULL, 'APPROVED', '2026-09-10 17:54:44', '2026-09-10 17:54:44'),
(9, '2026-09-11', 'SOD', 5, NULL, 'APPROVED', '2026-09-10 17:54:51', '2026-09-10 17:54:51'),
(10, '2026-09-11', 'EOD', 5, NULL, 'APPROVED', '2026-09-12 03:16:39', '2026-09-12 03:16:39'),
(11, '2026-09-12', 'SOD', 5, NULL, 'APPROVED', '2026-09-12 03:18:21', '2026-09-12 03:18:21'),
(12, '2026-09-12', 'EOD', 5, NULL, 'APPROVED', '2026-09-13 16:06:33', '2026-09-13 16:06:33'),
(13, '2026-09-14', 'SOD', 5, NULL, 'APPROVED', '2026-09-13 16:07:19', '2026-09-13 16:07:19'),
(14, '2026-09-14', 'EOD', 5, NULL, 'APPROVED', '2026-09-14 16:05:23', '2026-09-14 16:05:23'),
(15, '2026-09-15', 'SOD', 5, NULL, 'APPROVED', '2026-09-14 16:05:29', '2026-09-14 16:05:29'),
(16, '2026-09-15', 'EOD', 5, NULL, 'APPROVED', '2026-09-15 02:38:42', '2026-09-15 02:38:42'),
(17, '2026-09-16', 'SOD', 5, NULL, 'APPROVED', '2026-09-16 02:03:19', '2026-09-16 02:03:19'),
(18, '2026-09-16', 'EOD', 5, NULL, 'APPROVED', '2026-09-18 08:29:03', '2026-09-18 08:29:03'),
(19, '2026-09-18', 'SOD', 5, NULL, 'APPROVED', '2026-09-18 08:29:09', '2026-09-18 08:29:09'),
(20, '2026-09-18', 'EOD', 5, NULL, 'APPROVED', '2026-09-19 09:21:31', '2026-09-19 09:21:31'),
(21, '2026-09-19', 'SOD', 5, NULL, 'APPROVED', '2026-09-19 09:21:51', '2026-09-19 09:21:51'),
(22, '2026-09-19', 'EOD', 5, NULL, 'APPROVED', '2026-09-21 07:53:17', '2026-09-21 07:53:17'),
(23, '2026-09-21', 'SOD', 5, NULL, 'APPROVED', '2026-09-21 07:53:25', '2026-09-21 07:53:25'),
(24, '2026-09-21', 'EOD', 5, NULL, 'APPROVED', '2026-09-21 16:04:09', '2026-09-21 16:04:09'),
(25, '2026-09-22', 'SOD', 5, NULL, 'APPROVED', '2026-09-21 16:04:16', '2026-09-21 16:04:16'),
(26, '2026-09-22', 'EOD', 5, NULL, 'APPROVED', '2026-09-22 16:36:19', '2026-09-22 16:36:19'),
(27, '2026-09-23', 'SOD', 5, NULL, 'APPROVED', '2026-09-22 16:36:28', '2026-09-22 16:36:28'),
(28, '2026-09-23', 'EOD', 5, NULL, 'APPROVED', '2026-09-26 02:08:42', '2026-09-26 02:08:42'),
(29, '2026-09-26', 'SOD', 5, NULL, 'APPROVED', '2026-09-26 02:08:48', '2026-09-26 02:08:48'),
(30, '2026-09-26', 'EOD', 5, NULL, 'APPROVED', '2026-09-26 17:49:42', '2026-09-26 17:49:42'),
(31, '2026-09-27', 'SOD', 5, NULL, 'APPROVED', '2026-09-26 17:49:47', '2026-09-26 17:49:47'),
(32, '2026-09-27', 'EOD', 5, NULL, 'APPROVED', '2026-09-27 18:03:26', '2026-09-27 18:03:26'),
(33, '2026-09-28', 'SOD', 5, NULL, 'APPROVED', '2026-09-27 18:03:35', '2026-09-27 18:03:35');

-- --------------------------------------------------------

--
-- Table structure for table `inventory`
--

CREATE TABLE `inventory` (
  `Inventory_ID` int(11) NOT NULL,
  `Variant_ID` int(11) NOT NULL,
  `Quantity_In_Stock` int(11) NOT NULL DEFAULT 0,
  `Last_Updated` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `inventory`
--

INSERT INTO `inventory` (`Inventory_ID`, `Variant_ID`, `Quantity_In_Stock`, `Last_Updated`) VALUES
(1, 1, 2, '2026-09-14 23:12:06'),
(2, 2, 10, '2026-09-27 12:06:52'),
(3, 3, 9, '2026-09-14 17:17:10'),
(4, 4, 3, '2026-09-10 10:08:13'),
(5, 5, 3, '2026-09-10 10:08:13'),
(6, 6, 10, '2026-09-27 11:25:42'),
(7, 7, 2, '2026-09-27 20:11:52'),
(8, 8, 0, '2026-09-14 16:57:48'),
(9, 9, 11, '2026-09-09 18:06:09'),
(10, 10, 9, '2026-09-19 09:46:40'),
(11, 11, 0, '2026-09-19 08:31:30'),
(12, 12, 8, '2026-09-27 07:16:58'),
(13, 13, 14, '2026-09-27 11:55:24'),
(14, 14, 8, '2026-09-15 16:28:26'),
(15, 15, 6, '2026-09-27 20:11:52'),
(16, 16, 9, '2026-09-19 08:42:30'),
(17, 17, 8, '2026-09-19 08:42:30'),
(18, 18, 10, '2026-09-09 17:54:20'),
(19, 19, 0, '2026-09-19 08:31:30'),
(20, 20, 10, '2026-09-09 18:06:09'),
(21, 21, 0, '2026-09-15 02:29:51'),
(34, 30, 1, '2026-09-13 16:29:10'),
(35, 44, 1, '2026-09-13 16:29:10'),
(36, 22, 0, '2026-09-19 08:16:35'),
(37, 23, 0, '2026-09-18 08:59:47'),
(38, 24, 0, '2026-09-19 08:31:30');

-- --------------------------------------------------------

--
-- Table structure for table `notifications`
--

CREATE TABLE `notifications` (
  `Notification_ID` int(11) NOT NULL,
  `User_ID` int(11) DEFAULT NULL,
  `Target_Role` varchar(50) DEFAULT NULL,
  `Type` varchar(50) DEFAULT NULL,
  `Message` text DEFAULT NULL,
  `Link` varchar(255) DEFAULT NULL,
  `Is_Read` tinyint(1) DEFAULT 0,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `notifications`
--

INSERT INTO `notifications` (`Notification_ID`, `User_ID`, `Target_Role`, `Type`, `Message`, `Link`, `Is_Read`, `Created_At`) VALUES
(1, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 07, 2026 10:53 PM.', NULL, 1, '2026-09-07 14:53:37'),
(2, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 07, 2026 11:00 PM.', NULL, 1, '2026-09-07 15:00:46'),
(3, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 07, 2026 11:01 PM.', NULL, 1, '2026-09-07 15:01:04'),
(4, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 07, 2026 11:02 PM.', NULL, 1, '2026-09-07 15:02:15'),
(5, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 07, 2026 11:03 PM.', NULL, 1, '2026-09-07 15:03:06'),
(6, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 07, 2026 11:04 PM.', NULL, 1, '2026-09-07 15:04:22'),
(10, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 07, 2026 11:21 PM.', NULL, 1, '2026-09-07 15:21:15'),
(11, NULL, 'ADMIN', 'LOW_STOCK', '1 product(s) are running low on stock. Click to view details.', NULL, 1, '2026-09-07 15:21:15'),
(17, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 07, 2026 11:24 PM.', NULL, 1, '2026-09-07 15:24:22'),
(18, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 07, 2026 11:25 PM.', NULL, 1, '2026-09-07 15:25:53'),
(19, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 07, 2026 11:34 PM.', NULL, 1, '2026-09-07 15:34:21'),
(20, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 07, 2026 11:37 PM.', NULL, 1, '2026-09-07 15:37:20'),
(21, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 07, 2026 11:48 PM.', NULL, 1, '2026-09-07 15:48:45'),
(22, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 07, 2026 11:54 PM.', NULL, 1, '2026-09-07 15:54:24'),
(23, NULL, 'ADMIN', 'LOW_STOCK', '4 product(s) are running low on stock. Click to view details.', NULL, 1, '2026-09-08 15:35:39'),
(24, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 08, 2026 12:08 AM.', NULL, 1, '2026-09-07 16:08:29'),
(25, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 08, 2026 08:51 AM.', NULL, 1, '2026-09-08 00:51:31'),
(26, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 08, 2026 12:04 PM.', NULL, 1, '2026-09-08 04:04:24'),
(27, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 08, 2026 03:25 PM.', NULL, 1, '2026-09-08 07:25:22'),
(28, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 08, 2026 03:26 PM.', NULL, 1, '2026-09-08 07:26:18'),
(29, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 08, 2026 03:26 PM.', NULL, 1, '2026-09-08 07:26:49'),
(30, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 08, 2026 03:28 PM.', NULL, 1, '2026-09-08 07:28:30'),
(34, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 08, 2026 03:32 PM.', NULL, 1, '2026-09-08 07:32:37'),
(41, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 08, 2026 03:48 PM.', NULL, 1, '2026-09-08 07:48:03'),
(42, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 08, 2026 03:51 PM.', NULL, 1, '2026-09-08 07:51:55'),
(43, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 08, 2026 03:52 PM.', NULL, 1, '2026-09-08 07:52:05'),
(47, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 08, 2026 03:56 PM.', NULL, 1, '2026-09-08 07:56:13'),
(55, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 08, 2026 04:03 PM.', NULL, 1, '2026-09-08 08:03:27'),
(59, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 08, 2026 04:07 PM.', NULL, 1, '2026-09-08 08:07:08'),
(65, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 08, 2026 04:10 PM.', NULL, 1, '2026-09-08 08:10:48'),
(66, 17, 'CUSTOMER', 'ACCOUNT_UPDATE', 'Your password was changed successfully on Sep 08, 2026 at 04:55 PM. If you did not make this change, please contact support immediately.', 'profile.php', 1, '2026-09-08 08:55:03'),
(70, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 08, 2026 04:58 PM.', NULL, 1, '2026-09-08 08:58:17'),
(75, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 08, 2026 07:25 PM.', NULL, 1, '2026-09-08 11:25:16'),
(76, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 08, 2026 07:57 PM.', NULL, 1, '2026-09-08 11:57:16'),
(77, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 08, 2026 07:57 PM.', NULL, 1, '2026-09-08 11:57:59'),
(78, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 08, 2026 11:35 PM.', NULL, 1, '2026-09-08 15:35:39'),
(79, NULL, 'ADMIN', 'LOW_STOCK', '4 product(s) are running low on stock. Click to view details.', NULL, 1, '2026-09-08 16:01:12'),
(80, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 09, 2026 09:32 AM.', NULL, 1, '2026-09-09 01:32:02'),
(81, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 09, 2026 09:32 AM.', NULL, 1, '2026-09-09 01:32:56'),
(82, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 09, 2026 11:12 AM.', NULL, 1, '2026-09-09 03:12:03'),
(83, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 09, 2026 11:38 AM.', NULL, 1, '2026-09-09 03:38:40'),
(84, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 09, 2026 07:12 PM.', NULL, 1, '2026-09-09 11:12:48'),
(85, NULL, 'ADMIN', 'LOW_STOCK', '4 product(s) are running low on stock. Click to view details.', NULL, 1, '2026-09-09 16:10:14'),
(86, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 10, 2026 12:38 AM.', NULL, 1, '2026-09-09 16:38:28'),
(87, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 11, 2026 01:52 AM.', NULL, 1, '2026-09-10 17:52:11'),
(88, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 11, 2026 01:53 AM.', NULL, 1, '2026-09-10 17:53:20'),
(89, 19, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260911-0001. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=1', 1, '2026-09-10 17:54:13'),
(90, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260911-0001 placed by Francine Obis. Total: ₱3,800.00. Payment proof submitted.', 'sale_id=1', 1, '2026-09-10 17:54:13'),
(91, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260911-0001 placed by Francine Obis. Total: ₱3,800.00. Payment proof submitted.', 'sale_id=1', 1, '2026-09-10 17:54:13'),
(92, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 11, 2026 01:54 AM.', NULL, 1, '2026-09-10 17:54:32'),
(93, 19, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260911-0001 is now being prepared.', 'order_summary.php?id=1', 1, '2026-09-10 17:55:52'),
(94, 19, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260912-0003. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=2', 1, '2026-09-12 03:22:41'),
(95, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260912-0003 placed by Francine Obis. Total: ₱4,600.00. Payment proof submitted.', 'sale_id=3', 1, '2026-09-12 03:22:41'),
(96, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260912-0003 placed by Francine Obis. Total: ₱4,600.00. Payment proof submitted.', 'sale_id=3', 1, '2026-09-12 03:22:41'),
(97, 19, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260912-0003 is now being prepared.', 'order_summary.php?id=2', 1, '2026-09-12 03:23:16'),
(98, 19, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260912-0003 has been packed and is now preparing for shipment.', 'order_summary.php?id=2', 1, '2026-09-12 03:23:35'),
(99, 19, 'CUSTOMER', 'ORDER_UPDATE', 'A delivery rider has been assigned to your order #TRANS-20260912-0003.', 'order_summary.php?trans=TRANS-20260912-0003', 1, '2026-09-12 03:24:00'),
(100, 19, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260912-0003 is out for delivery! Please prepare ₱100.00 for your shipping fee (Cash on Delivery). Please keep your phone available.', 'order_summary.php?id=2', 1, '2026-09-12 03:24:14'),
(101, 19, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260912-0003 has been marked as delivered.', 'order_summary.php?id=2', 1, '2026-09-12 03:25:20'),
(102, 19, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260912-0003 has been successfully completed. Thank you for shopping with us!', NULL, 1, '2026-09-12 03:25:37'),
(103, NULL, 'ADMIN', 'DELIVERY_RECEIVED', '✅ Delivery confirmation received: Customer confirmed receipt of order #TRANS-20260912-0003. Order is now marked as Completed.', 'sale_id=3', 1, '2026-09-12 03:25:37'),
(104, NULL, 'CASHIER', 'DELIVERY_RECEIVED', '✅ Delivery confirmation received: Customer confirmed receipt of order #TRANS-20260912-0003. Order is now marked as Completed.', 'sale_id=3', 1, '2026-09-12 03:25:37'),
(105, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 12, 2026 11:30 AM.', NULL, 1, '2026-09-12 03:30:36'),
(106, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 12, 2026 11:37 AM.', NULL, 1, '2026-09-12 03:37:29'),
(107, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 12, 2026 11:39 AM.', NULL, 1, '2026-09-12 03:39:52'),
(108, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 12, 2026 11:44 AM.', NULL, 1, '2026-09-12 03:44:04'),
(109, 19, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260914-0004. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=3', 1, '2026-09-13 16:04:44'),
(110, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0004 placed by Francine Obis. Total: ₱3,800.00. Payment proof submitted.', 'sale_id=4', 1, '2026-09-13 16:04:44'),
(111, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0004 placed by Francine Obis. Total: ₱3,800.00. Payment proof submitted.', 'sale_id=4', 1, '2026-09-13 16:04:44'),
(112, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 14, 2026 12:05 AM.', NULL, 1, '2026-09-13 16:05:57'),
(113, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 14, 2026 12:06 AM.', NULL, 1, '2026-09-13 16:06:25'),
(114, NULL, 'ADMIN', 'LOW_STOCK', '1 product(s) are OUT OF STOCK and 3 product(s) are running low on stock. Click to view details.', NULL, 1, '2026-09-14 14:44:26'),
(115, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 14, 2026 01:28 AM.', NULL, 1, '2026-09-13 17:28:59'),
(116, 20, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260914-0005. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=4', 0, '2026-09-14 02:16:07'),
(117, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0005 placed by Juan Dela Cruz. Total: ₱4,600.00. Payment proof submitted.', 'sale_id=5', 1, '2026-09-14 02:16:07'),
(118, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0005 placed by Juan Dela Cruz. Total: ₱4,600.00. Payment proof submitted.', 'sale_id=5', 1, '2026-09-14 02:16:07'),
(119, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 14, 2026 11:28 AM.', NULL, 1, '2026-09-14 03:28:35'),
(120, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 14, 2026 11:49 AM.', NULL, 1, '2026-09-14 03:49:34'),
(121, 21, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260914-0006. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=5', 0, '2026-09-14 04:31:58'),
(122, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0006 placed by Kathryn Bernagul. Total: ₱4,600.00. Payment proof submitted.', 'sale_id=6', 1, '2026-09-14 04:31:58'),
(123, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0006 placed by Kathryn Bernagul. Total: ₱4,600.00. Payment proof submitted.', 'sale_id=6', 1, '2026-09-14 04:31:58'),
(124, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 14, 2026 02:04 PM.', NULL, 1, '2026-09-14 06:04:54'),
(125, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 14, 2026 02:15 PM.', NULL, 1, '2026-09-14 06:15:59'),
(126, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 14, 2026 02:16 PM.', NULL, 1, '2026-09-14 06:16:24'),
(127, 9, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 14, 2026 02:18 PM.', NULL, 1, '2026-09-14 06:18:33'),
(128, 9, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 14, 2026 02:19 PM.', NULL, 0, '2026-09-14 06:19:01'),
(129, 19, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260914-0007. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=6', 1, '2026-09-14 06:26:17'),
(130, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0007 placed by Francine Obis. Total: ₱2,000.00. Payment proof submitted.', 'sale_id=7', 1, '2026-09-14 06:26:17'),
(131, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0007 placed by Francine Obis. Total: ₱2,000.00. Payment proof submitted.', 'sale_id=7', 1, '2026-09-14 06:26:17'),
(132, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 14, 2026 02:27 PM.', NULL, 1, '2026-09-14 06:27:15'),
(133, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 14, 2026 02:28 PM.', NULL, 1, '2026-09-14 06:28:35'),
(134, 23, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260914-0008. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=7', 0, '2026-09-14 06:33:03'),
(135, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0008 placed by Kc Martin. Total: ₱5,300.00. Payment proof submitted.', 'sale_id=8', 1, '2026-09-14 06:33:03'),
(136, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0008 placed by Kc Martin. Total: ₱5,300.00. Payment proof submitted.', 'sale_id=8', 1, '2026-09-14 06:33:03'),
(137, 25, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260914-0009. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=8', 1, '2026-09-14 06:48:16'),
(138, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0009 placed by juan Dela cruz. Total: ₱4,795.00. Payment proof submitted.', 'sale_id=9', 1, '2026-09-14 06:48:16'),
(139, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0009 placed by juan Dela cruz. Total: ₱4,795.00. Payment proof submitted.', 'sale_id=9', 1, '2026-09-14 06:48:16'),
(140, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 14, 2026 02:48 PM.', NULL, 1, '2026-09-14 06:48:21'),
(141, 25, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0009 is now being prepared.', 'order_summary.php?id=8', 1, '2026-09-14 06:49:30'),
(142, 25, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0009 has been packed and is now preparing for shipment.', 'order_summary.php?id=8', 1, '2026-09-14 06:49:54'),
(143, 25, 'CUSTOMER', 'ORDER_UPDATE', 'A delivery rider has been assigned to your order #TRANS-20260914-0009.', 'order_summary.php?trans=TRANS-20260914-0009', 1, '2026-09-14 06:50:09'),
(144, 25, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0009 is out for delivery! Please prepare ₱120.00 for your shipping fee (Cash on Delivery). Please keep your phone available.', 'order_summary.php?id=8', 1, '2026-09-14 06:50:18'),
(145, 25, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0009 has been marked as delivered.', 'order_summary.php?id=8', 1, '2026-09-14 06:50:29'),
(146, 25, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0009 has been successfully completed. Thank you for shopping with us!', NULL, 1, '2026-09-14 06:50:45'),
(147, NULL, 'ADMIN', 'DELIVERY_RECEIVED', '✅ Delivery confirmation received: Customer confirmed receipt of order #TRANS-20260914-0009. Order is now marked as Completed.', 'sale_id=9', 1, '2026-09-14 06:50:45'),
(148, NULL, 'CASHIER', 'DELIVERY_RECEIVED', '✅ Delivery confirmation received: Customer confirmed receipt of order #TRANS-20260914-0009. Order is now marked as Completed.', 'sale_id=9', 1, '2026-09-14 06:50:45'),
(149, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 14, 2026 02:51 PM.', NULL, 1, '2026-09-14 06:51:36'),
(150, 25, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260914-0010. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=9', 1, '2026-09-14 06:54:11'),
(151, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0010 placed by juan Dela cruz. Total: ₱52,745.00. Payment proof submitted.', 'sale_id=10', 1, '2026-09-14 06:54:11'),
(152, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0010 placed by juan Dela cruz. Total: ₱52,745.00. Payment proof submitted.', 'sale_id=10', 1, '2026-09-14 06:54:11'),
(153, 27, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260914-0011. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=10', 1, '2026-09-14 06:59:32'),
(154, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0011 placed by Ronnel Vicente. Total: ₱3,800.00. Payment proof submitted.', 'sale_id=11', 1, '2026-09-14 06:59:32'),
(155, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0011 placed by Ronnel Vicente. Total: ₱3,800.00. Payment proof submitted.', 'sale_id=11', 1, '2026-09-14 06:59:32'),
(156, 29, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260914-0012. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=11', 0, '2026-09-14 07:14:24'),
(157, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0012 placed by Christian Gragida. Total: ₱4,600.00. Payment proof submitted.', 'sale_id=12', 1, '2026-09-14 07:14:24'),
(158, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0012 placed by Christian Gragida. Total: ₱4,600.00. Payment proof submitted.', 'sale_id=12', 1, '2026-09-14 07:14:24'),
(159, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 14, 2026 03:14 PM.', NULL, 1, '2026-09-14 07:14:34'),
(160, 29, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0012 is now being prepared.', 'order_summary.php?id=11', 0, '2026-09-14 07:15:32'),
(161, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 14, 2026 03:21 PM.', NULL, 1, '2026-09-14 07:21:51'),
(162, 31, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260914-0013. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=12', 0, '2026-09-14 07:28:31'),
(163, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0013 placed by Marielle Joyce Cuello. Total: ₱7,600.00. Payment proof submitted.', 'sale_id=13', 1, '2026-09-14 07:28:31'),
(164, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0013 placed by Marielle Joyce Cuello. Total: ₱7,600.00. Payment proof submitted.', 'sale_id=13', 1, '2026-09-14 07:28:31'),
(165, 31, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0013 is now being prepared.', 'order_summary.php?id=12', 0, '2026-09-14 07:29:20'),
(166, 31, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0013 has been packed and is now preparing for shipment.', 'order_summary.php?id=12', 0, '2026-09-14 07:29:30'),
(167, 30, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260914-0014. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=13', 0, '2026-09-14 07:29:42'),
(168, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0014 placed by Alexine Comia. Total: ₱7,600.00. Payment proof submitted.', 'sale_id=14', 1, '2026-09-14 07:29:42'),
(169, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0014 placed by Alexine Comia. Total: ₱7,600.00. Payment proof submitted.', 'sale_id=14', 1, '2026-09-14 07:29:42'),
(170, 30, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0014 is now being prepared.', 'order_summary.php?id=13', 0, '2026-09-14 07:30:58'),
(171, 30, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0014 has been packed and is now preparing for shipment.', 'order_summary.php?id=13', 0, '2026-09-14 07:31:03'),
(172, 30, 'CUSTOMER', 'ORDER_UPDATE', 'A delivery rider has been assigned to your order #TRANS-20260914-0014.', 'order_summary.php?trans=TRANS-20260914-0014', 0, '2026-09-14 07:31:36'),
(173, 30, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0014 is out for delivery! Please prepare ₱120.00 for your shipping fee (Cash on Delivery). Please keep your phone available.', 'order_summary.php?id=13', 0, '2026-09-14 07:31:43'),
(174, 31, 'CUSTOMER', 'ORDER_UPDATE', 'A delivery rider has been assigned to your order #TRANS-20260914-0013.', 'order_summary.php?trans=TRANS-20260914-0013', 0, '2026-09-14 07:31:58'),
(175, 31, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0013 is out for delivery! Please prepare ₱120.00 for your shipping fee (Cash on Delivery). Please keep your phone available.', 'order_summary.php?id=12', 0, '2026-09-14 07:32:04'),
(176, 30, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0014 has been marked as delivered.', 'order_summary.php?id=13', 0, '2026-09-14 07:32:11'),
(177, 31, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0013 has been marked as delivered.', 'order_summary.php?id=12', 0, '2026-09-14 07:32:15'),
(178, 33, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260914-0015. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=14', 0, '2026-09-14 07:53:15'),
(179, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0015 placed by John Gabriel Galang. Total: ₱8,590.00. Payment proof submitted.', 'sale_id=15', 1, '2026-09-14 07:53:15'),
(180, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0015 placed by John Gabriel Galang. Total: ₱8,590.00. Payment proof submitted.', 'sale_id=15', 1, '2026-09-14 07:53:15'),
(181, 33, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0015 is now being prepared.', 'order_summary.php?id=14', 1, '2026-09-14 07:53:43'),
(182, 34, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260914-0016. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=15', 0, '2026-09-14 07:55:36'),
(183, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0016 placed by John Kyle Agad. Total: ₱4,295.00. Payment proof submitted.', 'sale_id=16', 1, '2026-09-14 07:55:36'),
(184, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0016 placed by John Kyle Agad. Total: ₱4,295.00. Payment proof submitted.', 'sale_id=16', 1, '2026-09-14 07:55:36'),
(185, 34, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0016 is now being prepared.', 'order_summary.php?id=15', 0, '2026-09-14 07:56:08'),
(186, 34, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0016 has been packed and is now preparing for shipment.', 'order_summary.php?id=15', 0, '2026-09-14 07:56:18'),
(187, 35, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260914-0017. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=16', 0, '2026-09-14 07:57:33'),
(188, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0017 placed by Arianne Adalia. Total: ₱2,600.00. Payment proof submitted.', 'sale_id=17', 1, '2026-09-14 07:57:33'),
(189, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0017 placed by Arianne Adalia. Total: ₱2,600.00. Payment proof submitted.', 'sale_id=17', 1, '2026-09-14 07:57:33'),
(190, 36, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260914-0018. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=17', 0, '2026-09-14 08:22:10'),
(191, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0018 placed by Jairel Ivan Agrai. Total: ₱4,295.00. Payment proof submitted.', 'sale_id=18', 1, '2026-09-14 08:22:10'),
(192, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0018 placed by Jairel Ivan Agrai. Total: ₱4,295.00. Payment proof submitted.', 'sale_id=18', 1, '2026-09-14 08:22:10'),
(193, 36, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0018 is now being prepared.', 'order_summary.php?id=17', 0, '2026-09-14 08:22:27'),
(194, 36, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0018 has been packed and is now preparing for shipment.', 'order_summary.php?id=17', 0, '2026-09-14 08:22:42'),
(195, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 14, 2026 04:25 PM.', NULL, 1, '2026-09-14 08:25:51'),
(196, 37, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260914-0019. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=18', 0, '2026-09-14 08:26:22'),
(197, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0019 placed by Joaquin Bandalan. Total: ₱8,895.00. Payment proof submitted.', 'sale_id=19', 1, '2026-09-14 08:26:22'),
(198, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0019 placed by Joaquin Bandalan. Total: ₱8,895.00. Payment proof submitted.', 'sale_id=19', 1, '2026-09-14 08:26:22'),
(199, 37, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0019 is now being prepared.', 'order_summary.php?id=18', 0, '2026-09-14 08:27:01'),
(200, 38, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260914-0020. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=19', 1, '2026-09-14 09:00:58'),
(201, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0020 placed by Karylle Verdadero. Total: ₱2,600.00. Payment proof submitted.', 'sale_id=20', 1, '2026-09-14 09:00:58'),
(202, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0020 placed by Karylle Verdadero. Total: ₱2,600.00. Payment proof submitted.', 'sale_id=20', 1, '2026-09-14 09:00:58'),
(203, 39, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260914-0021. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=20', 0, '2026-09-14 09:03:22'),
(204, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0021 placed by Carl Maravilla. Total: ₱4,295.00. Payment proof submitted.', 'sale_id=21', 1, '2026-09-14 09:03:22'),
(205, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0021 placed by Carl Maravilla. Total: ₱4,295.00. Payment proof submitted.', 'sale_id=21', 1, '2026-09-14 09:03:22'),
(206, 39, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0021 is now being prepared.', 'order_summary.php?id=20', 1, '2026-09-14 09:05:00'),
(207, 38, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0020 is now being prepared.', 'order_summary.php?id=19', 1, '2026-09-14 09:05:09'),
(208, 39, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0021 has been packed and is now preparing for shipment.', 'order_summary.php?id=20', 0, '2026-09-14 09:05:18'),
(209, 39, 'CUSTOMER', 'ORDER_UPDATE', 'A delivery rider has been assigned to your order #TRANS-20260914-0021.', 'order_summary.php?trans=TRANS-20260914-0021', 0, '2026-09-14 09:06:37'),
(210, 39, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0021 is out for delivery! Please prepare ₱120.00 for your shipping fee (Cash on Delivery). Please keep your phone available.', 'order_summary.php?id=20', 0, '2026-09-14 09:06:49'),
(211, 39, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0021 has been marked as delivered.', 'order_summary.php?id=20', 0, '2026-09-14 09:06:55'),
(212, 38, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0020 has been packed and is now preparing for shipment.', 'order_summary.php?id=19', 1, '2026-09-14 09:07:05'),
(213, 38, 'CUSTOMER', 'ORDER_UPDATE', 'A delivery rider has been assigned to your order #TRANS-20260914-0020.', 'order_summary.php?trans=TRANS-20260914-0020', 1, '2026-09-14 09:07:21'),
(214, 38, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0020 is out for delivery! Please prepare ₱80.00 for your shipping fee (Cash on Delivery). Please keep your phone available.', 'order_summary.php?id=19', 1, '2026-09-14 09:07:38'),
(215, 38, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0020 has been marked as delivered.', 'order_summary.php?id=19', 1, '2026-09-14 09:07:43'),
(216, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 14, 2026 08:58 PM.', NULL, 1, '2026-09-14 12:58:23'),
(217, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 14, 2026 09:20 PM.', NULL, 1, '2026-09-14 13:20:58'),
(218, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 14, 2026 09:21 PM.', NULL, 1, '2026-09-14 13:21:24'),
(219, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 14, 2026 09:24 PM.', NULL, 1, '2026-09-14 13:24:01'),
(220, 35, 'CUSTOMER', 'ORDER_UPDATE', 'Unfortunately, your order #TRANS-20260914-0017 has been cancelled. Please contact customer support if you believe this was a mistake.', 'order_summary.php?id=16', 0, '2026-09-14 13:37:52'),
(221, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 14, 2026 09:55 PM.', NULL, 1, '2026-09-14 13:55:53'),
(222, 23, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0008 is now being prepared.', 'order_summary.php?id=7', 0, '2026-09-14 13:57:06'),
(223, 23, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0008 has been packed and is now preparing for shipment.', 'order_summary.php?id=7', 0, '2026-09-14 13:57:12'),
(224, 23, 'CUSTOMER', 'ORDER_UPDATE', 'A delivery rider has been assigned to your order #TRANS-20260914-0008.', 'order_summary.php?trans=TRANS-20260914-0008', 0, '2026-09-14 13:57:48'),
(225, 23, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0008 is out for delivery! Please prepare ₱120.00 for your shipping fee (Cash on Delivery). Please keep your phone available.', 'order_summary.php?id=7', 0, '2026-09-14 13:58:09'),
(226, 23, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0008 has been marked as delivered.', 'order_summary.php?id=7', 0, '2026-09-14 13:58:15'),
(227, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 14, 2026 10:14 PM.', NULL, 1, '2026-09-14 14:14:31'),
(228, 27, 'CUSTOMER', 'ORDER_UPDATE', 'Unfortunately, your order #TRANS-20260914-0011 has been cancelled. Please contact customer support if you believe this was a mistake.', 'order_summary.php?id=10', 0, '2026-09-14 14:20:51'),
(229, 25, 'CUSTOMER', 'ORDER_UPDATE', 'Unfortunately, your order #TRANS-20260914-0010 has been cancelled. Please contact customer support if you believe this was a mistake.', 'order_summary.php?id=9', 0, '2026-09-14 14:21:53'),
(230, 41, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260914-0022. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=21', 0, '2026-09-14 14:23:47'),
(231, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0022 placed by ROILIE ORACION. Total: ₱2,000.00. Payment proof submitted.', 'sale_id=22', 1, '2026-09-14 14:23:47'),
(232, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0022 placed by ROILIE ORACION. Total: ₱2,000.00. Payment proof submitted.', 'sale_id=22', 0, '2026-09-14 14:23:47'),
(233, 41, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0022 is now being prepared.', 'order_summary.php?id=21', 0, '2026-09-14 14:24:20'),
(234, 19, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260914-0023. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=22', 1, '2026-09-14 14:39:51'),
(235, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0023 placed by Francine Obis. Total: ₱9,590.00. Payment proof submitted.', 'sale_id=23', 1, '2026-09-14 14:39:51'),
(236, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0023 placed by Francine Obis. Total: ₱9,590.00. Payment proof submitted.', 'sale_id=23', 0, '2026-09-14 14:39:51'),
(237, 19, 'CUSTOMER', 'ORDER_UPDATE', 'Unfortunately, your order #TRANS-20260914-0023 has been cancelled. Please contact customer support if you believe this was a mistake.', 'order_summary.php?id=22', 1, '2026-09-14 14:40:18'),
(238, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 14, 2026 10:42 PM.', NULL, 1, '2026-09-14 14:42:11'),
(239, NULL, 'ADMIN', 'PENDING_PO', '1 purchase order(s) awaiting approval.', NULL, 1, '2026-09-14 14:42:11'),
(240, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 14, 2026 10:44 PM.', NULL, 0, '2026-09-14 14:44:26'),
(241, 42, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260914-0024. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=23', 1, '2026-09-14 15:01:21'),
(242, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0024 placed by rovic gamba. Total: ₱3,800.00. Payment proof submitted.', 'sale_id=24', 1, '2026-09-14 15:01:21'),
(243, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260914-0024 placed by rovic gamba. Total: ₱3,800.00. Payment proof submitted.', 'sale_id=24', 0, '2026-09-14 15:01:21'),
(244, 42, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260914-0024 is now being prepared.', 'order_summary.php?id=23', 1, '2026-09-14 15:02:04'),
(245, 19, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260915-0025. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=24', 1, '2026-09-14 16:04:11'),
(246, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0025 placed by Francine Obis. Total: ₱4,795.00. Payment proof submitted.', 'sale_id=25', 1, '2026-09-14 16:04:11'),
(247, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0025 placed by Francine Obis. Total: ₱4,795.00. Payment proof submitted.', 'sale_id=25', 0, '2026-09-14 16:04:11'),
(248, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 15, 2026 12:05 AM.', NULL, 1, '2026-09-14 16:05:17'),
(249, NULL, 'ADMIN', 'LOW_STOCK', '4 product(s) are OUT OF STOCK and 3 product(s) are running low on stock. Click to view details.', NULL, 1, '2026-09-15 02:33:40'),
(250, 19, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260915-0026. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=25', 1, '2026-09-14 16:15:42'),
(251, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0026 placed by Francine Obis. Total: ₱8,395.00. Payment proof submitted.', 'sale_id=26', 1, '2026-09-14 16:15:42'),
(252, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0026 placed by Francine Obis. Total: ₱8,395.00. Payment proof submitted.', 'sale_id=26', 0, '2026-09-14 16:15:42'),
(253, 19, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260915-0026 is now being prepared.', 'order_summary.php?id=25', 1, '2026-09-14 16:16:17'),
(254, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 15, 2026 12:17 AM.', NULL, 1, '2026-09-14 16:17:32'),
(255, 19, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260915-0027. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=26', 1, '2026-09-14 16:18:43'),
(256, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0027 placed by Francine Obis. Total: ₱1,500.00. Payment proof submitted.', 'sale_id=27', 1, '2026-09-14 16:18:43'),
(257, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0027 placed by Francine Obis. Total: ₱1,500.00. Payment proof submitted.', 'sale_id=27', 0, '2026-09-14 16:18:43'),
(258, 22, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260915-0028. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=27', 0, '2026-09-14 16:23:05'),
(259, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0028 placed by Vern Cenardo. Total: ₱1,500.00. Payment proof submitted.', 'sale_id=28', 1, '2026-09-14 16:23:05'),
(260, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0028 placed by Vern Cenardo. Total: ₱1,500.00. Payment proof submitted.', 'sale_id=28', 0, '2026-09-14 16:23:05'),
(261, 16, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260915-0029. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=28', 1, '2026-09-14 16:34:02'),
(262, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0029 placed by Xyrylle Matiga. Total: ₱3,800.00. Payment proof submitted.', 'sale_id=29', 1, '2026-09-14 16:34:02'),
(263, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0029 placed by Xyrylle Matiga. Total: ₱3,800.00. Payment proof submitted.', 'sale_id=29', 0, '2026-09-14 16:34:02'),
(264, 19, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260915-0030. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=29', 1, '2026-09-14 16:55:02'),
(265, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0030 placed by Francine Obis. Total: ₱1,500.00. Payment proof submitted.', 'sale_id=30', 1, '2026-09-14 16:55:02'),
(266, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0030 placed by Francine Obis. Total: ₱1,500.00. Payment proof submitted.', 'sale_id=30', 0, '2026-09-14 16:55:02'),
(267, 22, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260915-0031. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=30', 0, '2026-09-14 16:57:48'),
(268, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0031 placed by Vern Cenardo. Total: ₱1,500.00. Payment proof submitted.', 'sale_id=31', 1, '2026-09-14 16:57:48'),
(269, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0031 placed by Vern Cenardo. Total: ₱1,500.00. Payment proof submitted.', 'sale_id=31', 0, '2026-09-14 16:57:48'),
(270, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 15, 2026 01:02 AM.', NULL, 1, '2026-09-14 17:02:52'),
(271, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 15, 2026 01:03 AM.', NULL, 1, '2026-09-14 17:03:19'),
(272, 19, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260915-0032. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=31', 1, '2026-09-14 17:04:43'),
(273, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0032 placed by Francine Obis. Total: ₱3,000.00. Payment proof submitted.', 'sale_id=32', 1, '2026-09-14 17:04:43'),
(274, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0032 placed by Francine Obis. Total: ₱3,000.00. Payment proof submitted.', 'sale_id=32', 0, '2026-09-14 17:04:43'),
(275, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 15, 2026 01:10 AM.', NULL, 1, '2026-09-14 17:10:45'),
(276, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 15, 2026 01:12 AM.', NULL, 1, '2026-09-14 17:12:16'),
(277, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 15, 2026 01:25 AM.', NULL, 1, '2026-09-14 17:25:44'),
(278, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 15, 2026 07:05 AM.', NULL, 1, '2026-09-14 23:05:05'),
(279, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 15, 2026 07:05 AM.', NULL, 0, '2026-09-14 23:05:27'),
(280, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 15, 2026 07:53 AM.', NULL, 1, '2026-09-14 23:53:01'),
(281, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 15, 2026 08:19 AM.', NULL, 0, '2026-09-15 00:19:09'),
(282, 44, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260915-0034. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=32', 1, '2026-09-15 02:15:36'),
(283, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0034 placed by Rovic Pogi. Total: ₱3,600.00. Payment proof submitted.', 'sale_id=34', 1, '2026-09-15 02:15:36'),
(284, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0034 placed by Rovic Pogi. Total: ₱3,600.00. Payment proof submitted.', 'sale_id=34', 0, '2026-09-15 02:15:36'),
(285, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 15, 2026 10:23 AM.', NULL, 1, '2026-09-15 02:23:22'),
(286, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 15, 2026 10:27 AM.', NULL, 1, '2026-09-15 02:27:27'),
(287, 44, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260915-0035. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=33', 1, '2026-09-15 02:29:51'),
(288, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0035 placed by Rovic Pogi. Total: ₱8,595.00. Payment proof submitted.', 'sale_id=35', 1, '2026-09-15 02:29:51'),
(289, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0035 placed by Rovic Pogi. Total: ₱8,595.00. Payment proof submitted.', 'sale_id=35', 0, '2026-09-15 02:29:51'),
(290, 19, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260915-0036. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=34', 1, '2026-09-15 02:32:27'),
(291, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0036 placed by Francine Obis. Total: ₱4,795.00. Payment proof submitted.', 'sale_id=36', 1, '2026-09-15 02:32:27'),
(292, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0036 placed by Francine Obis. Total: ₱4,795.00. Payment proof submitted.', 'sale_id=36', 0, '2026-09-15 02:32:27'),
(293, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 15, 2026 10:33 AM.', NULL, 0, '2026-09-15 02:33:40'),
(294, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 15, 2026 10:36 AM.', NULL, 1, '2026-09-15 02:36:00'),
(295, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 15, 2026 10:41 AM.', NULL, 0, '2026-09-15 02:41:31'),
(296, 19, 'CUSTOMER', 'ORDER_UPDATE', 'Your payment proof for order #TRANS-20260915-0036 could not be verified. Please upload a clearer proof of payment to continue processing your order.', 'order_summary.php?id=34', 1, '2026-09-15 02:41:44'),
(297, NULL, 'ADMIN', 'ORDER_UPDATE', 'Customer re-uploaded proof of payment for order #TRANS-20260915-0036.', 'sale_id=36', 1, '2026-09-15 02:41:55'),
(298, NULL, 'CASHIER', 'ORDER_UPDATE', 'Customer re-uploaded proof of payment for order #TRANS-20260915-0036.', 'sale_id=36', 1, '2026-09-15 02:41:55'),
(299, 19, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260915-0036 is now being prepared.', 'order_summary.php?id=34', 1, '2026-09-15 02:47:13'),
(300, 19, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260915-0036 has been packed and is now preparing for shipment.', 'order_summary.php?id=34', 1, '2026-09-15 02:47:27'),
(301, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 15, 2026 10:57 AM.', NULL, 1, '2026-09-15 02:57:21'),
(302, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 15, 2026 11:08 AM.', NULL, 1, '2026-09-15 03:08:33'),
(303, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 15, 2026 12:07 PM.', NULL, 1, '2026-09-15 04:07:02'),
(304, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 15, 2026 12:07 PM.', NULL, 0, '2026-09-15 04:07:33'),
(305, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 15, 2026 01:07 PM.', NULL, 1, '2026-09-15 05:07:02'),
(306, 46, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260915-0037. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=35', 0, '2026-09-15 05:23:44'),
(307, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0037 placed by Vernalyn Cenardo. Total: ₱4,600.00. Payment proof submitted.', 'sale_id=37', 1, '2026-09-15 05:23:44'),
(308, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0037 placed by Vernalyn Cenardo. Total: ₱4,600.00. Payment proof submitted.', 'sale_id=37', 0, '2026-09-15 05:23:44'),
(309, 46, 'CUSTOMER', 'ORDER_UPDATE', 'Your payment proof for order #TRANS-20260915-0037 could not be verified. Please upload a clearer proof of payment to continue processing your order.', 'order_summary.php?id=35', 1, '2026-09-15 05:25:19'),
(310, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 15, 2026 01:34 PM.', NULL, 1, '2026-09-15 05:34:40'),
(311, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 15, 2026 01:48 PM.', NULL, 0, '2026-09-15 05:48:55'),
(312, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 15, 2026 02:27 PM.', NULL, 1, '2026-09-15 06:27:03'),
(313, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 15, 2026 02:29 PM.', NULL, 0, '2026-09-15 06:29:47'),
(314, 46, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260915-0039. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=36', 0, '2026-09-15 06:31:36'),
(315, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0039 placed by Vernalyn Cenardo. Total: ₱4,500.00. Payment proof submitted.', 'sale_id=39', 1, '2026-09-15 06:31:36'),
(316, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0039 placed by Vernalyn Cenardo. Total: ₱4,500.00. Payment proof submitted.', 'sale_id=39', 0, '2026-09-15 06:31:36'),
(317, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 15, 2026 02:32 PM.', NULL, 1, '2026-09-15 06:32:46'),
(318, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 15, 2026 03:40 PM.', NULL, 0, '2026-09-15 07:40:05'),
(319, 16, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260915-0040. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=37', 1, '2026-09-15 07:43:13'),
(320, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0040 placed by Xyrylle Matigaa. Total: ₱4,795.00. Payment proof submitted.', 'sale_id=40', 1, '2026-09-15 07:43:13'),
(321, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0040 placed by Xyrylle Matigaa. Total: ₱4,795.00. Payment proof submitted.', 'sale_id=40', 0, '2026-09-15 07:43:13'),
(322, 16, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260915-0040 is now being prepared.', 'order_summary.php?id=37', 1, '2026-09-15 07:43:50'),
(323, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 15, 2026 03:52 PM.', NULL, 1, '2026-09-15 07:52:05'),
(324, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 15, 2026 04:08 PM.', NULL, 1, '2026-09-15 08:08:22'),
(325, 16, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260915-0041. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=38', 1, '2026-09-15 08:12:21'),
(326, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0041 placed by Xyrylle Matigaa. Total: ₱4,600.00. Payment proof submitted.', 'sale_id=41', 1, '2026-09-15 08:12:21'),
(327, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260915-0041 placed by Xyrylle Matigaa. Total: ₱4,600.00. Payment proof submitted.', 'sale_id=41', 0, '2026-09-15 08:12:21'),
(328, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 15, 2026 04:12 PM.', NULL, 0, '2026-09-15 08:12:38'),
(329, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 15, 2026 05:02 PM.', NULL, 1, '2026-09-15 09:02:41'),
(330, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 15, 2026 05:21 PM.', NULL, 0, '2026-09-15 09:21:36'),
(331, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 15, 2026 07:05 PM.', NULL, 1, '2026-09-15 11:05:08'),
(332, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 15, 2026 07:07 PM.', NULL, 1, '2026-09-15 11:07:22'),
(333, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 15, 2026 08:37 PM.', NULL, 0, '2026-09-15 12:37:01');
INSERT INTO `notifications` (`Notification_ID`, `User_ID`, `Target_Role`, `Type`, `Message`, `Link`, `Is_Read`, `Created_At`) VALUES
(334, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 15, 2026 08:52 PM.', NULL, 1, '2026-09-15 12:52:09'),
(335, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 15, 2026 09:07 PM.', NULL, 1, '2026-09-15 13:07:50'),
(336, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 15, 2026 09:11 PM.', NULL, 1, '2026-09-15 13:11:09'),
(337, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 15, 2026 09:31 PM.', NULL, 1, '2026-09-15 13:31:05'),
(338, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 15, 2026 09:33 PM.', NULL, 1, '2026-09-15 13:33:50'),
(339, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 15, 2026 09:34 PM.', NULL, 1, '2026-09-15 13:34:31'),
(340, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 15, 2026 09:37 PM.', NULL, 1, '2026-09-15 13:37:26'),
(341, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 15, 2026 10:21 PM.', NULL, 1, '2026-09-15 14:21:16'),
(342, 48, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260916-0043. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=39', 0, '2026-09-15 16:28:26'),
(343, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260916-0043 placed by Pierre Benedict De Castro. Total: ₱7,200.00. Payment proof submitted.', 'sale_id=43', 1, '2026-09-15 16:28:26'),
(344, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260916-0043 placed by Pierre Benedict De Castro. Total: ₱7,200.00. Payment proof submitted.', 'sale_id=43', 0, '2026-09-15 16:28:26'),
(345, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 16, 2026 10:02 AM.', NULL, 1, '2026-09-16 02:02:31'),
(346, NULL, 'ADMIN', 'LOW_STOCK', '4 product(s) are OUT OF STOCK and 4 product(s) are running low on stock. Click to view details.', NULL, 1, '2026-09-16 02:02:31'),
(347, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 16, 2026 10:03 AM.', NULL, 1, '2026-09-16 02:03:11'),
(348, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 16, 2026 10:03 AM.', NULL, 0, '2026-09-16 02:03:42'),
(349, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 16, 2026 10:04 AM.', NULL, 0, '2026-09-16 02:04:42'),
(350, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 16, 2026 10:06 AM.', NULL, 1, '2026-09-16 02:06:35'),
(351, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 16, 2026 11:20 AM.', NULL, 0, '2026-09-16 03:20:40'),
(352, 19, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260916-0044. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=40', 1, '2026-09-16 03:21:22'),
(353, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260916-0044 placed by Francine Obis. Total: ₱4,295.00. Payment proof submitted.', 'sale_id=44', 1, '2026-09-16 03:21:22'),
(354, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260916-0044 placed by Francine Obis. Total: ₱4,295.00. Payment proof submitted.', 'sale_id=44', 0, '2026-09-16 03:21:22'),
(355, 19, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260916-0044 is now being prepared.', 'order_summary.php?id=40', 1, '2026-09-16 03:21:45'),
(356, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 16, 2026 11:21 AM.', NULL, 1, '2026-09-16 03:21:58'),
(357, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 16, 2026 07:49 PM.', NULL, 1, '2026-09-16 11:49:19'),
(358, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 16, 2026 10:25 PM.', NULL, 0, '2026-09-16 14:25:08'),
(359, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 17, 2026 09:22 PM.', NULL, 0, '2026-09-17 13:22:31'),
(360, NULL, 'ADMIN', 'LOW_STOCK', '4 product(s) are OUT OF STOCK and 4 product(s) are running low on stock. Click to view details.', NULL, 1, '2026-09-17 13:22:31'),
(361, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 18, 2026 04:16 PM.', NULL, 0, '2026-09-18 08:16:14'),
(362, NULL, 'ADMIN', 'LOW_STOCK', '5 product(s) are OUT OF STOCK and 4 product(s) are running low on stock. Click to view details.', NULL, 1, '2026-09-18 09:00:03'),
(363, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 18, 2026 04:25 PM.', NULL, 1, '2026-09-18 08:25:25'),
(364, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 18, 2026 04:28 PM.', NULL, 0, '2026-09-18 08:28:38'),
(365, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 18, 2026 04:29 PM.', NULL, 0, '2026-09-18 08:29:23'),
(366, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 18, 2026 04:34 PM.', NULL, 1, '2026-09-18 08:34:39'),
(367, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 18, 2026 04:35 PM.', NULL, 0, '2026-09-18 08:35:50'),
(368, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 18, 2026 04:40 PM.', NULL, 0, '2026-09-18 08:40:05'),
(369, 19, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260918-0045. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=41', 1, '2026-09-18 08:40:06'),
(370, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260918-0045 placed by Francine Obis. Total: ₱4,795.00. Payment proof submitted.', 'sale_id=45', 1, '2026-09-18 08:40:06'),
(371, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260918-0045 placed by Francine Obis. Total: ₱4,795.00. Payment proof submitted.', 'sale_id=45', 0, '2026-09-18 08:40:06'),
(372, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 18, 2026 04:51 PM.', NULL, 1, '2026-09-18 08:51:01'),
(373, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 18, 2026 04:55 PM.', NULL, 0, '2026-09-18 08:55:12'),
(374, 19, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260918-0046. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=42', 1, '2026-09-18 08:59:47'),
(375, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260918-0046 placed by Francine Obis. Total: ₱23,975.00. Payment proof submitted.', 'sale_id=46', 1, '2026-09-18 08:59:47'),
(376, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260918-0046 placed by Francine Obis. Total: ₱23,975.00. Payment proof submitted.', 'sale_id=46', 0, '2026-09-18 08:59:47'),
(377, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 18, 2026 05:00 PM.', NULL, 0, '2026-09-18 09:00:02'),
(378, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 18, 2026 05:02 PM.', NULL, 1, '2026-09-18 09:02:37'),
(379, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 18, 2026 11:10 PM.', NULL, 0, '2026-09-18 15:10:38'),
(380, 16, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260915-0041 is now being prepared.', 'order_summary.php?id=38', 1, '2026-09-18 15:10:52'),
(381, 16, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260915-0041 has been packed and is now preparing for shipment.', 'order_summary.php?id=38', 1, '2026-09-18 15:10:59'),
(382, 16, 'CUSTOMER', 'ORDER_UPDATE', 'A delivery rider has been assigned to your order #TRANS-20260915-0041.', 'order_summary.php?trans=TRANS-20260915-0041', 1, '2026-09-18 15:11:16'),
(383, 16, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260915-0041 is out for delivery! Please prepare ₱120.00 for your shipping fee (Cash on Delivery). Please keep your phone available.', 'order_summary.php?id=38', 1, '2026-09-18 15:11:36'),
(384, 16, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260915-0041 has been marked as delivered.', 'order_summary.php?id=38', 1, '2026-09-18 15:11:42'),
(385, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 18, 2026 11:11 PM.', NULL, 1, '2026-09-18 15:11:55'),
(386, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 19, 2026 01:40 PM.', NULL, 0, '2026-09-19 05:40:58'),
(387, NULL, 'ADMIN', 'LOW_STOCK', '11 product(s) are OUT OF STOCK and 3 product(s) are running low on stock. Click to view details.', NULL, 1, '2026-09-19 09:19:05'),
(388, 22, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260919-0047. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=43', 0, '2026-09-19 08:03:21'),
(389, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260919-0047 placed by Vern Cenardo. Total: ₱3,000.00. Payment proof submitted.', 'sale_id=47', 1, '2026-09-19 08:03:21'),
(390, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260919-0047 placed by Vern Cenardo. Total: ₱3,000.00. Payment proof submitted.', 'sale_id=47', 0, '2026-09-19 08:03:21'),
(391, 55, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260919-0048. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=44', 1, '2026-09-19 08:16:35'),
(392, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260919-0048 placed by Rachelle Lucban. Total: ₱12,885.00. Payment proof submitted.', 'sale_id=48', 1, '2026-09-19 08:16:35'),
(393, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260919-0048 placed by Rachelle Lucban. Total: ₱12,885.00. Payment proof submitted.', 'sale_id=48', 0, '2026-09-19 08:16:35'),
(394, 54, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260919-0049. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=45', 1, '2026-09-19 08:31:30'),
(395, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260919-0049 placed by Hahshhshsh Hahshhshs. Total: ₱72,800.00. Payment proof submitted.', 'sale_id=49', 1, '2026-09-19 08:31:30'),
(396, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260919-0049 placed by Hahshhshsh Hahshhshs. Total: ₱72,800.00. Payment proof submitted.', 'sale_id=49', 0, '2026-09-19 08:31:30'),
(397, 16, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260919-0050. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=46', 1, '2026-09-19 08:37:27'),
(398, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260919-0050 placed by Xyrylle Matigaa. Total: ₱3,600.00. Payment proof submitted.', 'sale_id=50', 1, '2026-09-19 08:37:27'),
(399, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260919-0050 placed by Xyrylle Matigaa. Total: ₱3,600.00. Payment proof submitted.', 'sale_id=50', 0, '2026-09-19 08:37:27'),
(400, 54, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260919-0051. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=47', 1, '2026-09-19 08:42:30'),
(401, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260919-0051 placed by Hahshhshsh Hahshhshs. Total: ₱19,800.00. Payment proof submitted.', 'sale_id=51', 1, '2026-09-19 08:42:30'),
(402, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260919-0051 placed by Hahshhshsh Hahshhshs. Total: ₱19,800.00. Payment proof submitted.', 'sale_id=51', 0, '2026-09-19 08:42:30'),
(403, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 19, 2026 05:19 PM.', NULL, 1, '2026-09-19 09:19:05'),
(404, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 19, 2026 05:21 PM.', NULL, 0, '2026-09-19 09:21:10'),
(405, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 19, 2026 05:23 PM.', NULL, 0, '2026-09-19 09:23:20'),
(406, 19, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260919-0052. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=48', 0, '2026-09-19 09:46:40'),
(407, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260919-0052 placed by Francine Obis. Total: ₱2,700.00. Payment proof submitted.', 'sale_id=52', 1, '2026-09-19 09:46:40'),
(408, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260919-0052 placed by Francine Obis. Total: ₱2,700.00. Payment proof submitted.', 'sale_id=52', 0, '2026-09-19 09:46:40'),
(409, 19, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260919-0053. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=49', 0, '2026-09-19 10:09:40'),
(410, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260919-0053 placed by Francine Obis. Total: ₱3,000.00. Payment proof submitted.', 'sale_id=53', 1, '2026-09-19 10:09:40'),
(411, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260919-0053 placed by Francine Obis. Total: ₱3,000.00. Payment proof submitted.', 'sale_id=53', 0, '2026-09-19 10:09:40'),
(412, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 19, 2026 07:26 PM.', NULL, 0, '2026-09-19 11:26:35'),
(413, 57, 'CUSTOMER', 'ORDER_PLACED', 'You have placed order #TRANS-20260919-0054. Your payment proof has been submitted and is currently awaiting admin verification.', 'order_summary.php?id=50', 1, '2026-09-19 12:21:36'),
(414, NULL, 'ADMIN', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260919-0054 placed by Bianca Guirre. Total: ₱3,000.00. Payment proof submitted.', 'sale_id=54', 1, '2026-09-19 12:21:36'),
(415, NULL, 'CASHIER', 'NEW_ONLINE_ORDER', 'New online order #TRANS-20260919-0054 placed by Bianca Guirre. Total: ₱3,000.00. Payment proof submitted.', 'sale_id=54', 1, '2026-09-19 12:21:36'),
(416, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 21, 2026 12:08 AM.', NULL, 1, '2026-09-20 16:08:20'),
(417, NULL, 'ADMIN', 'LOW_STOCK', '11 product(s) are OUT OF STOCK and 3 product(s) are running low on stock. Click to view details.', NULL, 1, '2026-09-20 16:08:20'),
(418, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 21, 2026 03:52 PM.', NULL, 0, '2026-09-21 07:52:55'),
(419, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 21, 2026 03:53 PM.', NULL, 0, '2026-09-21 07:53:08'),
(420, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 21, 2026 03:53 PM.', NULL, 0, '2026-09-21 07:53:45'),
(423, 16, 'CUSTOMER', 'ORDER_UPDATE', 'We\'re sorry to hear that you haven\'t received your order #TRANS-20260915-0041 yet. Your response has been recorded and our staff will contact you to verify your concern.', 'order_summary.php?id=38', 1, '2026-09-21 07:54:12'),
(424, NULL, 'ADMIN', 'DELIVERY_CONCERN', '⚠️ Delivery Confirmation Pending: Order #TRANS-20260915-0041 — Customer has not yet confirmed receipt of the order. Please verify delivery with the customer and rider.', 'sale_id=41', 1, '2026-09-21 07:54:12'),
(425, NULL, 'CASHIER', 'DELIVERY_CONCERN', '⚠️ Delivery Confirmation Pending: Order #TRANS-20260915-0041 — Customer has not yet confirmed receipt of the order. Please verify delivery with the customer and rider.', 'sale_id=41', 1, '2026-09-21 07:54:12'),
(426, 57, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260919-0054 is now being prepared.', 'order_summary.php?id=50', 0, '2026-09-21 15:38:40'),
(427, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 22, 2026 12:04 AM.', NULL, 0, '2026-09-21 16:04:02'),
(428, NULL, 'ADMIN', 'LOW_STOCK', '11 product(s) are OUT OF STOCK and 3 product(s) are running low on stock. Click to view details.', NULL, 1, '2026-09-21 16:04:02'),
(429, 19, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260919-0052 is now being prepared.', 'order_summary.php?id=48', 0, '2026-09-21 16:15:48'),
(430, 17, 'CUSTOMER', 'ACCOUNT_UPDATE', 'Your password was changed successfully on Sep 22, 2026 at 02:57 PM. If you did not make this change, please contact support immediately.', 'profile.php', 1, '2026-09-22 06:57:38'),
(431, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 22, 2026 02:58 PM.', NULL, 0, '2026-09-22 06:58:15'),
(432, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 22, 2026 07:21 PM.', NULL, 1, '2026-09-22 11:21:37'),
(433, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 22, 2026 09:47 PM.', NULL, 0, '2026-09-22 13:47:26'),
(434, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 22, 2026 10:40 PM.', NULL, 1, '2026-09-22 14:40:35'),
(435, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 22, 2026 10:51 PM.', NULL, 0, '2026-09-22 14:51:03'),
(436, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 22, 2026 11:47 PM.', NULL, 0, '2026-09-22 15:47:04'),
(437, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 22, 2026 11:47 PM.', NULL, 1, '2026-09-22 15:47:52'),
(438, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 22, 2026 11:50 PM.', NULL, 0, '2026-09-22 15:50:17'),
(439, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 22, 2026 11:57 PM.', NULL, 1, '2026-09-22 15:57:53'),
(440, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 23, 2026 12:15 AM.', NULL, 0, '2026-09-22 16:15:17'),
(441, NULL, 'ADMIN', 'LOW_STOCK', '11 product(s) are OUT OF STOCK and 4 product(s) are running low on stock. Click to view details.', NULL, 1, '2026-09-23 14:29:34'),
(442, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 23, 2026 12:16 AM.', NULL, 1, '2026-09-22 16:16:10'),
(443, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 23, 2026 12:36 AM.', NULL, 0, '2026-09-22 16:36:03'),
(444, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 23, 2026 12:37 AM.', NULL, 0, '2026-09-22 16:37:13'),
(445, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 23, 2026 02:09 AM.', NULL, 0, '2026-09-22 18:09:24'),
(446, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 23, 2026 03:14 AM.', NULL, 1, '2026-09-22 19:14:11'),
(447, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 23, 2026 03:15 AM.', NULL, 0, '2026-09-22 19:15:10'),
(448, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 23, 2026 03:47 AM.', NULL, 1, '2026-09-22 19:47:05'),
(449, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 23, 2026 08:47 AM.', NULL, 0, '2026-09-23 00:47:54'),
(450, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 23, 2026 10:29 PM.', NULL, 1, '2026-09-23 14:29:34'),
(451, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 23, 2026 11:27 PM.', NULL, 1, '2026-09-23 15:27:56'),
(452, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 23, 2026 11:38 PM.', NULL, 1, '2026-09-23 15:38:15'),
(453, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 26, 2026 10:08 AM.', NULL, 1, '2026-09-26 02:08:17'),
(454, NULL, 'ADMIN', 'LOW_STOCK', '11 product(s) are OUT OF STOCK and 4 product(s) are running low on stock. Click to view details.', NULL, 1, '2026-09-26 02:08:17'),
(455, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 26, 2026 10:08 AM.', NULL, 0, '2026-09-26 02:08:36'),
(456, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 26, 2026 10:10 AM.', NULL, 0, '2026-09-26 02:10:56'),
(457, 54, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260919-0051 is now being prepared.', 'order_summary.php?id=47', 0, '2026-09-26 02:11:52'),
(458, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 26, 2026 02:01 PM.', NULL, 1, '2026-09-26 06:01:57'),
(459, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 26, 2026 02:38 PM.', NULL, 0, '2026-09-26 06:38:30'),
(460, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 26, 2026 02:43 PM.', NULL, 1, '2026-09-26 06:43:33'),
(461, 19, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260919-0053 is now being prepared.', 'order_summary.php?id=49', 0, '2026-09-26 07:47:06'),
(462, 54, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260919-0049 is now being prepared.', 'order_summary.php?id=45', 0, '2026-09-26 07:48:21'),
(463, 16, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260919-0050 is now being prepared.', 'order_summary.php?id=46', 1, '2026-09-26 07:54:56'),
(464, 19, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260918-0046 is now being prepared.', 'order_summary.php?id=42', 0, '2026-09-26 08:02:58'),
(465, 55, 'CUSTOMER', 'ORDER_UPDATE', 'Great news! Your payment for order #TRANS-20260919-0048 has been verified. We are now preparing your order.', 'order_summary.php?id=44', 0, '2026-09-26 08:18:47'),
(466, 22, 'CUSTOMER', 'ORDER_UPDATE', 'Great news! Your payment for order #TRANS-20260919-0047 has been verified. We are now preparing your order.', 'order_summary.php?id=43', 0, '2026-09-26 08:20:36'),
(467, 19, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260918-0046 has been packed and is now preparing for shipment.', 'order_summary.php?id=42', 0, '2026-09-26 08:21:18'),
(468, 19, 'CUSTOMER', 'ORDER_UPDATE', 'Great news! Your payment for order #TRANS-20260918-0045 has been verified. We are now preparing your order.', 'order_summary.php?id=41', 0, '2026-09-26 08:42:48'),
(469, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 26, 2026 05:53 PM.', NULL, 1, '2026-09-26 09:53:19'),
(470, 19, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260918-0045 is now being prepared.', 'order_summary.php?id=41', 0, '2026-09-26 09:55:05'),
(471, 19, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260918-0045 has been packed and is now preparing for shipment.', 'order_summary.php?id=41', 0, '2026-09-26 09:55:22'),
(472, 22, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260919-0047 is now being prepared.', 'order_summary.php?id=43', 0, '2026-09-26 09:55:30'),
(473, 48, 'CUSTOMER', 'ORDER_UPDATE', 'Great news! Your payment for order #TRANS-20260916-0043 has been verified. We are now preparing your order.', 'order_summary.php?id=39', 0, '2026-09-26 09:56:54'),
(474, 48, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260916-0043 has been packed and is now preparing for shipment.', 'order_summary.php?id=39', 0, '2026-09-26 10:03:14'),
(475, 55, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260919-0048 has been packed and is now preparing for shipment.', 'order_summary.php?id=44', 0, '2026-09-26 10:04:23'),
(476, 16, 'CUSTOMER', 'ORDER_UPDATE', 'Great news! Your payment for order #TRANS-20260915-0029 has been verified. We are now preparing your order.', 'order_summary.php?id=28', 0, '2026-09-26 10:04:44'),
(477, 16, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260915-0029 has been packed and is now preparing for shipment.', 'order_summary.php?id=28', 0, '2026-09-26 10:04:56'),
(478, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 26, 2026 06:11 PM.', NULL, 0, '2026-09-26 10:11:45'),
(479, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 26, 2026 06:28 PM.', NULL, 1, '2026-09-26 10:28:44'),
(480, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 26, 2026 06:29 PM.', NULL, 1, '2026-09-26 10:29:24'),
(481, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 27, 2026 01:48 AM.', NULL, 0, '2026-09-26 17:48:54'),
(482, NULL, 'ADMIN', 'LOW_STOCK', '7 product(s) are OUT OF STOCK and 3 product(s) are running low on stock. Click to view details.', NULL, 1, '2026-09-27 08:13:20'),
(483, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 27, 2026 01:58 AM.', NULL, 1, '2026-09-26 17:58:15'),
(484, NULL, 'ADMIN', 'PENDING_PO', '1 purchase order(s) awaiting approval.', NULL, 1, '2026-09-27 01:40:48'),
(485, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 27, 2026 02:01 AM.', NULL, 0, '2026-09-26 18:01:19'),
(486, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 27, 2026 02:08 AM.', NULL, 0, '2026-09-26 18:08:50'),
(487, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 27, 2026 09:31 AM.', NULL, 0, '2026-09-27 01:31:18'),
(488, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 27, 2026 09:33 AM.', NULL, 1, '2026-09-27 01:33:47'),
(489, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 27, 2026 09:34 AM.', NULL, 0, '2026-09-27 01:34:13'),
(490, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 27, 2026 09:40 AM.', NULL, 0, '2026-09-27 01:40:09'),
(491, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 27, 2026 09:40 AM.', NULL, 1, '2026-09-27 01:40:48'),
(492, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 27, 2026 09:53 AM.', NULL, 0, '2026-09-27 01:53:30'),
(493, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 27, 2026 09:54 AM.', NULL, 1, '2026-09-27 01:54:45'),
(494, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 27, 2026 10:11 AM.', NULL, 0, '2026-09-27 02:11:15'),
(495, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 27, 2026 10:12 AM.', NULL, 0, '2026-09-27 02:12:12'),
(496, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 27, 2026 10:13 AM.', NULL, 0, '2026-09-27 02:13:01'),
(497, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 27, 2026 10:32 AM.', NULL, 1, '2026-09-27 02:32:01'),
(498, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 27, 2026 11:46 AM.', NULL, 1, '2026-09-27 03:46:25'),
(499, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 27, 2026 12:35 PM.', NULL, 0, '2026-09-27 04:35:56'),
(500, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 27, 2026 07:02 PM.', NULL, 0, '2026-09-27 11:02:28'),
(501, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 27, 2026 07:02 PM.', NULL, 1, '2026-09-27 11:02:38'),
(502, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 27, 2026 07:02 PM.', NULL, 0, '2026-09-27 11:02:54'),
(503, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 27, 2026 07:03 PM.', NULL, 0, '2026-09-27 11:03:21'),
(504, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 27, 2026 07:08 PM.', NULL, 0, '2026-09-27 11:08:05'),
(505, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 27, 2026 07:09 PM.', NULL, 0, '2026-09-27 11:09:06'),
(506, 46, 'CUSTOMER', 'ORDER_UPDATE', 'Great news! Your payment for order #TRANS-20260915-0039 has been verified. We are now preparing your order.', 'order_summary.php?id=36', 0, '2026-09-27 11:31:07'),
(507, 16, 'CUSTOMER', 'ORDER_UPDATE', 'A delivery rider has been assigned to your order #TRANS-20260915-0029.', 'order_summary.php?trans=TRANS-20260915-0029', 0, '2026-09-27 11:41:31'),
(508, 22, 'CUSTOMER', 'ORDER_UPDATE', 'A delivery rider has been assigned to your order #TRANS-20260919-0047.', 'order_summary.php?trans=TRANS-20260919-0047', 0, '2026-09-27 11:51:12'),
(509, 46, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260915-0039 has been packed and is now preparing for shipment.', 'order_summary.php?id=36', 0, '2026-09-27 12:07:03'),
(510, 16, 'CUSTOMER', 'ORDER_UPDATE', 'Your order #TRANS-20260915-0029 is out for delivery! Please prepare ₱120.00 for your shipping fee (Cash on Delivery). Please keep your phone available.', 'order_summary.php?id=28', 0, '2026-09-27 12:10:22'),
(511, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 27, 2026 08:46 PM.', NULL, 0, '2026-09-27 12:46:16'),
(512, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 28, 2026 02:02 AM.', NULL, 0, '2026-09-27 18:02:20'),
(513, NULL, 'ADMIN', 'LOW_STOCK', '7 product(s) are OUT OF STOCK and 4 product(s) are running low on stock. Click to view details.', NULL, 0, '2026-09-27 20:15:45'),
(514, NULL, 'ADMIN', 'PENDING_PO', '1 purchase order(s) awaiting approval.', NULL, 0, '2026-09-27 18:02:20'),
(515, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 28, 2026 02:02 AM.', NULL, 0, '2026-09-27 18:02:49'),
(516, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 28, 2026 02:03 AM.', NULL, 0, '2026-09-27 18:03:18'),
(517, 1, 'ADMIN', 'LOGIN', 'You have logged in successfully as ADMIN on Sep 28, 2026 02:03 AM.', NULL, 0, '2026-09-27 18:03:52'),
(518, 19, 'CUSTOMER', 'ORDER_UPDATE', 'Great news! Your payment for order #TRANS-20260915-0027 has been verified. We are now preparing your order.', 'order_summary.php?id=26', 0, '2026-09-27 18:10:55'),
(519, 19, 'CUSTOMER', 'ORDER_UPDATE', 'Your walk-in purchase #TRANS-20260928-0064 is complete. You redeemed 24 loyalty points (₱24.00).', 'notifications.php', 1, '2026-09-27 20:11:52'),
(520, 5, 'INVENTORY_STAFF', 'LOGIN', 'You have logged in successfully as INVENTORY_STAFF on Sep 28, 2026 04:18 AM.', NULL, 0, '2026-09-27 20:18:33'),
(521, 8, 'CASHIER', 'LOGIN', 'You have logged in successfully as CASHIER on Sep 28, 2026 04:25 AM.', NULL, 0, '2026-09-27 20:25:52');

-- --------------------------------------------------------

--
-- Table structure for table `pos_cart_sessions`
--

CREATE TABLE `pos_cart_sessions` (
  `user_id` int(11) NOT NULL,
  `cart_data` longtext DEFAULT NULL,
  `discount_percentage` decimal(5,2) DEFAULT 0.00,
  `discount_fixed` decimal(10,2) DEFAULT 0.00,
  `order_type` varchar(50) DEFAULT 'walk-in',
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `pos_cart_sessions`
--

INSERT INTO `pos_cart_sessions` (`user_id`, `cart_data`, `discount_percentage`, `discount_fixed`, `order_type`, `updated_at`) VALUES
(8, '[{\"variant_id\":\"6\",\"brand\":\"Nike\",\"name\":\"Air Force1\",\"variant_display\":\"10US \\/ Triple White\",\"price\":3500,\"quantity\":1,\"max_stock\":10,\"is_shoes\":true,\"image\":\"https:\\/\\/encrypted-tbn0.gstatic.com\\/images?q=tbn:ANd9GcRqWzjrnYPMw7qvvEE7XU_SLqZ9h4YL2yUhlfdc6Jxk9zQz6y0rLHqwCJ_C&s=10\"},{\"variant_id\":7,\"brand\":\"Adidas\",\"name\":\"3-Stripes Cushioned Crew Socks\",\"variant_display\":\"One Size \\/ US \\/ Triple White\",\"price\":0,\"quantity\":1,\"max_stock\":2,\"is_freebie\":true,\"is_shoes\":false,\"image\":\"https:\\/\\/assets.adidas.com\\/images\\/w_600,f_auto,q_auto\\/9ce225fa239e4406b394af66005d0b7f_9366\\/Cushioned_3-Stripes_Crew_Socks_3-Pack_White_GC3270_03_standard.jpg\"}]', 0.00, 0.00, 'walk-in', '2026-09-27 20:34:09');

-- --------------------------------------------------------

--
-- Table structure for table `products`
--

CREATE TABLE `products` (
  `Product_ID` int(11) NOT NULL,
  `Brand` varchar(50) NOT NULL,
  `Category_ID` int(11) NOT NULL,
  `Product_Name` varchar(50) NOT NULL,
  `Code_Name` varchar(50) DEFAULT NULL,
  `Cost_Price` decimal(10,2) NOT NULL,
  `Selling_Price` decimal(10,2) NOT NULL,
  `Image_Path` varchar(255) DEFAULT NULL,
  `Status` enum('ACTIVE','INACTIVE','DISCONTINUED') DEFAULT 'ACTIVE',
  `Date_Added` timestamp NOT NULL DEFAULT current_timestamp(),
  `Updated_At` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `Avg_Rating` decimal(3,2) NOT NULL DEFAULT 0.00,
  `Review_Count` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `products`
--

INSERT INTO `products` (`Product_ID`, `Brand`, `Category_ID`, `Product_Name`, `Code_Name`, `Cost_Price`, `Selling_Price`, `Image_Path`, `Status`, `Date_Added`, `Updated_At`, `Avg_Rating`, `Review_Count`) VALUES
(1, 'Nike', 2, 'Nike Victori Slides', 'NIK-NIVISL', 450.00, 500.00, 'https://static.nike.com/a/images/t_web_pdp_936_v2/f_auto,u_9ddf04c7-2a9a-4d76-add1-d15af8f0263d,c_scale,fl_relative,w_1.0,h_1.0,fl_layer_apply/a73abbc4-d1a5-425d-b341-927d4b1ada96/NIKE+VICTORI+ONE+SLIDE.png', 'ACTIVE', '2026-09-07 15:07:09', '2026-09-07 15:07:09', 0.00, 0),
(2, 'Nike', 1, 'Air Jordan 4', 'JOR-AIJO4-2', 1500.00, 2000.00, 'https://media.karousell.com/media/photos/products/2024/12/9/j4_metallic_red_for_men__women_1733738926_40336b6d_progressive.jpg', 'ACTIVE', '2026-09-07 07:09:28', '2026-09-07 07:09:28', 0.00, 0),
(3, 'Nike', 1, 'Air Jordan 4', 'JOR-AIJO4', 1500.00, 2000.00, 'https://media.karousell.com/media/photos/products/2024/12/9/j4_metallic_red_for_men__women_1733738926_40336b6d_progressive.jpg', 'ACTIVE', '2026-09-07 15:15:15', '2026-09-10 07:11:12', 0.00, 0),
(4, 'Nike', 1, 'Nike P-6000', 'NIK-NIP6', 2500.00, 3000.00, 'https://static.nike.com/a/images/t_web_pdp_936_v2/f_auto,u_9ddf04c7-2a9a-4d76-add1-d15af8f0263d,c_scale,fl_relative,w_1.0,h_1.0,fl_layer_apply/52bae160-25b0-4f71-b5c6-aabd47f9dc64/W+NIKE+P-6000.png', 'ACTIVE', '2026-09-07 15:38:37', '2026-09-07 15:38:37', 0.00, 0),
(5, 'Nike', 1, 'Air Force1', 'NIK-AIFO', 2000.00, 3500.00, 'https://encrypted-tbn0.gstatic.com/images?q=tbn:ANd9GcRqWzjrnYPMw7qvvEE7XU_SLqZ9h4YL2yUhlfdc6Jxk9zQz6y0rLHqwCJ_C&s=10', 'ACTIVE', '2026-09-08 04:12:53', '2026-09-26 18:02:24', 0.00, 0),
(6, 'Adidas', 6, '3-Stripes Cushioned Crew Socks', 'ADI-3SCUCR', 15.00, 16.00, 'https://assets.adidas.com/images/w_600,f_auto,q_auto/9ce225fa239e4406b394af66005d0b7f_9366/Cushioned_3-Stripes_Crew_Socks_3-Pack_White_GC3270_03_standard.jpg', 'ACTIVE', '2026-09-08 16:03:04', '2026-09-27 01:31:59', 0.00, 0),
(7, 'Adidas', 1, 'Samba OG', 'ADI-SAOG', 1200.00, 1500.00, 'https://assets.adidas.com/images/h_2000,f_auto,q_auto,fl_lossy,c_fill,g_auto/d0561b42bd25442e9144a8bf0119046b_9366/Samba_OG_Shoes_Black_B75807_09_standard.jpg', 'ACTIVE', '2026-09-09 01:38:31', '2026-09-09 01:38:31', 0.00, 0),
(8, 'Nike', 1, 'Sabrina 2', 'NIK-SA2', 3200.00, 4000.00, 'https://encrypted-tbn0.gstatic.com/images?q=tbn:ANd9GcTlIVCk7Lad0xRupIch6w3t7TzD3c3pMs-N7oYQ4kWxfHBsRpS4MGFHwYv5&s=10', 'ACTIVE', '2026-09-09 16:15:10', '2026-09-09 16:20:44', 0.00, 0),
(9, 'Nike', 2, 'Jordan Hydro 2', 'NIK-JOHY2', 1200.00, 2700.00, 'https://encrypted-tbn0.gstatic.com/images?q=tbn:ANd9GcQ-8L13FYBzAE7EG5hGDGJs2mf_iE7eDp0Tm_hGRQ2O1w&s', 'ACTIVE', '2026-09-09 16:26:07', '2026-09-09 17:14:52', 0.00, 0),
(10, 'Nike', 2, 'Jordan Hydro 4', 'NIK-JOHY4', 1200.00, 1500.00, 'https://i.ebayimg.com/00/s/MTAwMFgxNDAw/z/1NEAAOSwd9hmDkC0/$_57.JPG?set_id=8800005007', 'ACTIVE', '2026-09-09 16:51:36', '2026-09-09 17:19:22', 0.00, 0),
(11, 'Nike', 2, 'Jordan Hydro 11', 'NIK-JOHY11', 1200.00, 1800.00, 'https://encrypted-tbn0.gstatic.com/images?q=tbn:ANd9GcRTrIPfyeyJ9NPHvSAkGkBFEJWZML3GMBndnYZgvjGv2w&s', 'ACTIVE', '2026-09-09 16:54:51', '2026-09-09 17:18:09', 0.00, 0),
(12, 'New Balance', 1, 'NB 530', 'NEW-NB53', 2500.00, 3000.00, 'https://d2ob0iztsaxy5v.cloudfront.net/product/197812/1978122360m4_zm.jpg', 'ACTIVE', '2026-09-09 17:02:30', '2026-09-09 17:02:30', 0.00, 0),
(13, 'Nike', 1, 'GT Cut Academy', 'NIK-GTCUAC', 2000.00, 2600.00, 'https://www.manelsanchez.com/uploads/media/images/800x800/nike-air-zoom-g-t-cut-academy-alabaster-1.jpg.webp', 'ACTIVE', '2026-09-09 17:11:27', '2026-09-09 17:11:27', 0.00, 0),
(14, 'Nike', 1, 'A\'ja Wilson 2', 'NIK-AJWI2', 3300.00, 5600.00, 'https://static.nike.com/a/images/t_web_pdp_535_v2/f_auto,u_9ddf04c7-2a9a-4d76-add1-d15af8f0263d,c_scale,fl_relative,w_1.0,h_1.0,fl_layer_apply/e40d6afe-af55-449c-a424-641bbd1b2be4/A%27TWO+EP.png', 'ACTIVE', '2026-09-09 17:32:56', '2026-09-27 01:36:41', 0.00, 0),
(15, 'Nike', 1, 'Kobe 8 Protro', 'NIK-KO8PR', 4000.00, 4500.00, 'https://d2cva83hdk3bwc.cloudfront.net/nike-kobe-8-protro-wolf-grey-white-3.jpg', 'ACTIVE', '2026-09-09 17:48:40', '2026-09-09 17:48:40', 0.00, 0),
(16, 'Nike', 1, 'Shox TL', 'NIK-SHTL', 4000.00, 4600.00, 'https://levelshoes.co.za/cdn/shop/files/pixelcut-export-1721842239441.png?v=1721842932', 'ACTIVE', '2026-09-09 18:01:00', '2026-09-09 18:01:00', 0.00, 0),
(17, 'Nike', 1, 'Sabrina 3', 'NIK-SA3', 3000.00, 3800.00, 'https://2app.kicksonfire.com/kofapp/upload/events_images/ipad_nike-sabrina-3-night-purple-white-0.png', 'ACTIVE', '2026-09-09 18:09:24', '2026-09-09 18:09:24', 0.00, 0),
(19, 'Nike', 3, 'Varsity Elite', 'NIK-VAEL', 4000.00, 4295.00, 'https://static.nike.com/a/images/t_web_pdp_535_v2/f_auto,u_9ddf04c7-2a9a-4d76-add1-d15af8f0263d,c_scale,fl_relative,w_1.0,h_1.0,fl_layer_apply/a5a5c0c1-faea-422d-9b28-cf99f3d588d8/NK+VARSITY+ELITE+BKPK.png', 'ACTIVE', '2026-09-14 06:12:08', '2026-09-14 06:12:08', 0.00, 0),
(20, 'Nike', 4, 'Luka Dončić Los Angeles Lakers Icon Edition 2022/2', 'NIK-LUDOLO', 4500.00, 4795.00, 'https://static.nike.com/a/images/t_web_pdp_535_v2/f_auto,u_9ddf04c7-2a9a-4d76-add1-d15af8f0263d,c_scale,fl_relative,w_1.0,h_1.0,fl_layer_apply/a9de5c36-c3f9-498c-a1e8-48be750478b0/LAL+MNK+DF+SWGMN+JSY+ICN+22.png', 'ACTIVE', '2026-09-14 06:15:32', '2026-09-14 06:50:56', 4.00, 1);

-- --------------------------------------------------------

--
-- Table structure for table `product_reviews`
--

CREATE TABLE `product_reviews` (
  `Review_ID` int(11) NOT NULL,
  `Sale_ID` int(11) NOT NULL,
  `Item_ID` int(11) NOT NULL,
  `Variant_ID` int(11) NOT NULL,
  `Product_ID` int(11) NOT NULL,
  `Customer_ID` int(11) DEFAULT NULL,
  `Rating` tinyint(4) NOT NULL CHECK (`Rating` >= 1 and `Rating` <= 5),
  `Comment` text DEFAULT NULL,
  `Image_Paths` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`Image_Paths`)),
  `Is_Active` tinyint(4) NOT NULL DEFAULT 1,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp(),
  `Updated_At` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `product_reviews`
--

INSERT INTO `product_reviews` (`Review_ID`, `Sale_ID`, `Item_ID`, `Variant_ID`, `Product_ID`, `Customer_ID`, `Rating`, `Comment`, `Image_Paths`, `Is_Active`, `Created_At`, `Updated_At`) VALUES
(1, 9, 18, 23, 20, 25, 4, 'Haha', NULL, 1, '2026-09-14 06:50:56', '2026-09-14 06:50:56');

-- --------------------------------------------------------

--
-- Table structure for table `product_variants`
--

CREATE TABLE `product_variants` (
  `Variant_ID` int(11) NOT NULL,
  `Product_ID` int(11) NOT NULL,
  `Size_ID` int(11) NOT NULL,
  `Color_ID` int(11) NOT NULL,
  `SKU` varchar(50) NOT NULL,
  `Barcode` varchar(50) DEFAULT NULL,
  `Image` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `product_variants`
--

INSERT INTO `product_variants` (`Variant_ID`, `Product_ID`, `Size_ID`, `Color_ID`, `SKU`, `Barcode`, `Image`) VALUES
(1, 1, 2, 1, 'NIK-NIVI-9-BLAC-0001', '10101010101010101001', 'https://static.nike.com/a/images/t_web_pdp_936_v2/f_auto,u_9ddf04c7-2a9a-4d76-add1-d15af8f0263d,c_scale,fl_relative,w_1.0,h_1.0,fl_layer_apply/a73abbc4-d1a5-425d-b341-927d4b1ada96/NIKE+VICTORI+ONE+SLIDE.png'),
(2, 2, 3, 2, 'NIK-AIJO-10-MERE-0002', '1010100102010101010010', 'https://media.karousell.com/media/photos/products/2024/12/9/j4_metallic_red_for_men__women_1733738926_40336b6d_progressive.jpg'),
(3, 3, 3, 2, 'NIK-AIJO-10-MERE-0003', '101010100101010010020', 'https://media.karousell.com/media/photos/products/2024/12/9/j4_metallic_red_for_men__women_1733738926_40336b6d_progressive.jpg'),
(4, 3, 3, 3, 'NIK-AIJO-10-PUMO-0003', '100010101010100102020', 'https://i.ebayimg.com/images/g/20cAAOSwza1nFxUR/s-l400.jpg'),
(5, 4, 4, 4, 'NIK-NIP6-8-MESI-0004', '102000909090010100101', 'https://static.nike.com/a/images/t_web_pdp_936_v2/f_auto,u_9ddf04c7-2a9a-4d76-add1-d15af8f0263d,c_scale,fl_relative,w_1.0,h_1.0,fl_layer_apply/52bae160-25b0-4f71-b5c6-aabd47f9dc64/W+NIKE+P-6000.png'),
(6, 5, 3, 5, 'NIK-AIFO-10-TRWH-0005', '1234567890', 'https://encrypted-tbn0.gstatic.com/images?q=tbn:ANd9GcRqWzjrnYPMw7qvvEE7XU_SLqZ9h4YL2yUhlfdc6Jxk9zQz6y0rLHqwCJ_C&s=10'),
(7, 6, 1, 5, 'ADI-3SCU-ONESIZE-WHIT-0006', '0918737829928383', 'https://assets.adidas.com/images/w_600,f_auto,q_auto/9ce225fa239e4406b394af66005d0b7f_9366/Cushioned_3-Stripes_Crew_Socks_3-Pack_White_GC3270_03_standard.jpg'),
(8, 7, 3, 1, 'ADI-SAOG-10-BLAC-0007', '037600110723', 'https://assets.adidas.com/images/h_2000,f_auto,q_auto,fl_lossy,c_fill,g_auto/d0561b42bd25442e9144a8bf0119046b_9366/Samba_OG_Shoes_Black_B75807_09_standard.jpg'),
(9, 8, 2, 7, 'NIK-SA2-9-ICBL-0008', '70917413874836', 'https://encrypted-tbn0.gstatic.com/images?q=tbn:ANd9GcTlIVCk7Lad0xRupIch6w3t7TzD3c3pMs-N7oYQ4kWxfHBsRpS4MGFHwYv5&s=10'),
(10, 9, 2, 8, 'NIK-JOHY-9-GLIT-0009', '7091741387483', 'https://encrypted-tbn0.gstatic.com/images?q=tbn:ANd9GcQ-8L13FYBzAE7EG5hGDGJs2mf_iE7eDp0Tm_hGRQ2O1w&s'),
(11, 10, 2, 9, 'NIK-JOHY-9-INBL-0010', '89907352631', 'https://i.ebayimg.com/00/s/MTAwMFgxNDAw/z/1NEAAOSwd9hmDkC0/$_57.JPG?set_id=8800005007'),
(12, 11, 2, 10, 'NIK-JOHY-9-SILV-0011', '35173691491', 'https://encrypted-tbn0.gstatic.com/images?q=tbn:ANd9GcRTrIPfyeyJ9NPHvSAkGkBFEJWZML3GMBndnYZgvjGv2w&s'),
(13, 12, 2, 11, 'NEW-NB53-9-PINK-0012', '53127391401246', 'https://d2ob0iztsaxy5v.cloudfront.net/product/197812/1978122360m4_zm.jpg'),
(14, 13, 3, 12, 'NIK-GTCU-10-BLAL-0013', '247829497174', 'https://www.manelsanchez.com/uploads/media/images/800x800/nike-air-zoom-g-t-cut-academy-alabaster-1.jpg.webp'),
(15, 14, 3, 13, 'NIK-AJWI-10-PIUP-0014', '51672918240137', 'https://static.nike.com/a/images/t_web_pdp_535_v2/f_auto,u_9ddf04c7-2a9a-4d76-add1-d15af8f0263d,c_scale,fl_relative,w_1.0,h_1.0,fl_layer_apply/e40d6afe-af55-449c-a424-641bbd1b2be4/A%27TWO+EP.png'),
(16, 15, 3, 14, 'NIK-KO8P-10-WOGR-0015', '1637127`9047', 'https://d2cva83hdk3bwc.cloudfront.net/nike-kobe-8-protro-wolf-grey-white-3.jpg'),
(17, 15, 3, 15, 'NIK-KO8P-10-UNRE-0015', '3167247190401', 'https://static.nike.com/a/images/t_web_pdp_535_v2/f_auto,u_9ddf04c7-2a9a-4d76-add1-d15af8f0263d,c_scale,fl_relative,w_1.0,h_1.0,fl_layer_apply/ce461667-e439-4862-b648-64f1d5ecb612/KOBE+VIII+PROTRO.png'),
(18, 12, 2, 16, 'NEW-NB53-9-WSGR-0012', '16327140197436', 'https://cms-cdn.thesolesupplier.co.uk/2023/01/new-balance-530-white-silver-grey-mr530ad-side_w672_h672_pad_.jpg.webp'),
(19, 16, 3, 1, 'NIK-SHTL-10-BLAC-0016', '4829845196530984', 'https://levelshoes.co.za/cdn/shop/files/pixelcut-export-1721842239441.png?v=1721842932'),
(20, 8, 3, 18, 'NIK-SA2-10-BLLA-0008', '619247109274', 'https://footwearnews.com/wp-content/uploads/2025/02/nike-sabrina-2-black-label-ib3871-001-1-5-edited.jpeg?resize=300'),
(21, 17, 4, 19, 'NIK-SA3-8-NIPU-0017', '18471408190734832', 'https://2app.kicksonfire.com/kofapp/upload/events_images/ipad_nike-sabrina-3-night-purple-white-0.png'),
(22, 19, 1, 1, 'NIK-VAEL-ONESIZE-BLAC-0019', '62153183691623', 'https://static.nike.com/a/images/t_web_pdp_535_v2/f_auto,u_9ddf04c7-2a9a-4d76-add1-d15af8f0263d,c_scale,fl_relative,w_1.0,h_1.0,fl_layer_apply/a5a5c0c1-faea-422d-9b28-cf99f3d588d8/NK+VARSITY+ELITE+BKPK.png'),
(23, 20, 7, 20, 'NIK-LUDO-XL-AMAR-0020', '7316923712', 'https://static.nike.com/a/images/t_web_pdp_535_v2/f_auto,u_9ddf04c7-2a9a-4d76-add1-d15af8f0263d,c_scale,fl_relative,w_1.0,h_1.0,fl_layer_apply/a9de5c36-c3f9-498c-a1e8-48be750478b0/LAL+MNK+DF+SWGMN+JSY+ICN+22.png'),
(24, 14, 2, 1, 'NIK-AJWI-9-BLAC-0014', '01930938', '');

-- --------------------------------------------------------

--
-- Table structure for table `promotions`
--

CREATE TABLE `promotions` (
  `Promo_ID` int(11) NOT NULL,
  `Promo_Name` varchar(100) NOT NULL,
  `Discount_Type` enum('PERCENTAGE','FIXED','PROMOTIONAL_PRICE','B1T1') NOT NULL,
  `Discount_Value` decimal(10,2) DEFAULT 0.00,
  `Start_Date` date NOT NULL,
  `Start_DateTime` datetime DEFAULT NULL,
  `End_Date` date NOT NULL,
  `End_DateTime` datetime DEFAULT NULL,
  `Is_Active` tinyint(1) DEFAULT 1,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `promotions`
--

INSERT INTO `promotions` (`Promo_ID`, `Promo_Name`, `Discount_Type`, `Discount_Value`, `Start_Date`, `Start_DateTime`, `End_Date`, `End_DateTime`, `Is_Active`, `Created_At`) VALUES
(5, 'Ber moths sale', 'FIXED', 100.00, '2026-09-13', '2026-09-13 11:11:00', '2026-09-13', '2026-09-13 23:11:00', 0, '2026-09-13 08:19:53'),
(8, 'B1T1', 'B1T1', 0.00, '2026-09-11', '2026-09-11 11:11:00', '2026-11-14', '2026-11-14 23:11:00', 0, '2026-09-13 08:53:06'),
(11, 'BTT1', 'B1T1', 0.00, '2026-09-11', '2026-09-11 11:11:00', '2026-09-15', '2026-09-15 23:11:00', 0, '2026-09-13 09:53:17'),
(12, 'Ber moth sales', 'FIXED', 200.00, '2026-09-18', '2026-09-18 11:11:00', '2026-09-18', '2026-09-18 23:11:00', 0, '2026-09-18 09:03:29');

-- --------------------------------------------------------

--
-- Table structure for table `promotion_products`
--

CREATE TABLE `promotion_products` (
  `Promo_ID` int(11) NOT NULL,
  `Variant_ID` int(11) NOT NULL,
  `Original_Price` decimal(10,2) DEFAULT NULL,
  `Qty_Limit` int(11) DEFAULT NULL,
  `Qty_Used` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `promotion_products`
--

INSERT INTO `promotion_products` (`Promo_ID`, `Variant_ID`, `Original_Price`, `Qty_Limit`, `Qty_Used`) VALUES
(5, 13, NULL, 3, 3),
(8, 8, NULL, 2, 2),
(8, 18, NULL, 2, 2),
(11, 13, NULL, 1, 1),
(11, 15, NULL, 4, 4),
(11, 18, NULL, 1, 0),
(12, 13, NULL, 2, 1);

-- --------------------------------------------------------

--
-- Table structure for table `purchase_orders`
--

CREATE TABLE `purchase_orders` (
  `Purchase_Order_ID` int(11) NOT NULL,
  `PO_Number` varchar(50) NOT NULL,
  `Variant_ID` int(11) NOT NULL,
  `Quantity_Ordered` int(11) NOT NULL,
  `Quantity_Received` int(11) DEFAULT 0,
  `Supplier_ID` int(11) NOT NULL,
  `User_ID` int(11) NOT NULL,
  `Cost_Price` decimal(10,2) NOT NULL,
  `Total_Cost` decimal(12,2) NOT NULL,
  `Order_Date` timestamp NOT NULL DEFAULT current_timestamp(),
  `Expected_Date` date DEFAULT NULL,
  `Received_Date` date DEFAULT NULL,
  `Status` enum('PENDING','RECEIVED','CANCELLED','APPROVED','REJECTED') DEFAULT 'PENDING',
  `Notes` text DEFAULT NULL,
  `Reason` text DEFAULT NULL,
  `Approved_By` varchar(50) NOT NULL,
  `Received_By` varchar(50) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `purchase_orders`
--

INSERT INTO `purchase_orders` (`Purchase_Order_ID`, `PO_Number`, `Variant_ID`, `Quantity_Ordered`, `Quantity_Received`, `Supplier_ID`, `User_ID`, `Cost_Price`, `Total_Cost`, `Order_Date`, `Expected_Date`, `Received_Date`, `Status`, `Notes`, `Reason`, `Approved_By`, `Received_By`) VALUES
(1, 'PO-20260914-0001', 3, 10, 10, 4, 5, 1500.00, 15000.00, '2026-09-14 14:41:45', '2026-09-14', '2026-09-14', 'RECEIVED', '', '', '', ''),
(2, 'PO-20260926-0001', 7, 10, 10, 1, 5, 15.00, 150.00, '2026-09-26 11:29:57', '0000-00-00', '2026-09-27', 'RECEIVED', '', '', '', ''),
(3, 'PO-20260927-0001', 6, 10, 10, 1, 5, 2000.00, 20000.00, '2026-09-26 17:56:36', '0000-00-00', '2026-09-27', 'RECEIVED', '', '', '', ''),
(4, 'PO-20260927-0002', 15, 10, 10, 1, 5, 3300.00, 33000.00, '2026-09-27 01:33:02', '0000-00-00', '2026-09-27', 'RECEIVED', '', '', '', ''),
(5, 'PO-20260927-0002', 24, 10, 0, 1, 5, 3300.00, 33000.00, '2026-09-27 01:33:02', '0000-00-00', NULL, 'PENDING', '', '', '', ''),
(6, 'PO-20260927-0003', 2, 10, 10, 1, 1, 1500.00, 15000.00, '2026-09-27 01:46:48', '0000-00-00', '2026-09-27', 'RECEIVED', '', '', '', ''),
(7, 'PO-20260927-0003', 12, 10, 8, 1, 1, 1200.00, 12000.00, '2026-09-27 01:46:48', '0000-00-00', '2026-09-27', 'RECEIVED', '', '', '', ''),
(8, 'PO-20260927-0003', 11, 10, 0, 1, 1, 1200.00, 12000.00, '2026-09-27 01:46:48', '0000-00-00', '2026-09-27', 'RECEIVED', '', '', '', '');

-- --------------------------------------------------------

--
-- Table structure for table `rtv_records`
--

CREATE TABLE `rtv_records` (
  `rtv_id` int(11) NOT NULL,
  `Variant_ID` int(11) DEFAULT NULL,
  `Supplier_ID` int(11) NOT NULL,
  `Quantity` int(11) NOT NULL,
  `Reason` text DEFAULT NULL,
  `Processor` varchar(255) DEFAULT NULL,
  `Authorized_by` varchar(255) DEFAULT NULL,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp(),
  `Status` varchar(50) NOT NULL DEFAULT 'PENDING',
  `Rider_Name` varchar(100) DEFAULT NULL,
  `Rider_Contact` varchar(50) DEFAULT NULL,
  `Rider_Vehicle` varchar(100) DEFAULT NULL,
  `PO_ID` int(11) DEFAULT NULL,
  `Sale_ID` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `rtv_records`
--

INSERT INTO `rtv_records` (`rtv_id`, `Variant_ID`, `Supplier_ID`, `Quantity`, `Reason`, `Processor`, `Authorized_by`, `Created_At`, `Status`, `Rider_Name`, `Rider_Contact`, `Rider_Vehicle`, `PO_ID`, `Sale_ID`) VALUES
(1, 8, 1, 1, '[Supplier Defect] Damaged Product Note: [SUPPLIER_DEFECT] damage from Damage Activity Number 091126-0047', 'John Doe', 'Miguel Olinares', '2026-09-10 17:58:19', 'REJECTED', 'Jhiro Martin', '09876543212', 'N0921', NULL, NULL),
(2, 15, 1, 1, '[Supplier Defect] Damaged Product Note: [SUPPLIER_DEFECT] damaged from Damage Activity Number 091526-0063', 'John Doe', NULL, '2026-09-14 23:08:06', 'RIDER_ASSIGNED', 'Jhiro Holland', '639082361811', 'N02Y728', NULL, NULL),
(3, 8, 1, 1, 'Customer Return (Defective) from Sale #TRANS-20260911-0002. Reason: damage', 'Liza Soberano', NULL, '2026-09-14 23:11:47', 'PENDING', NULL, NULL, NULL, NULL, 2),
(4, 13, 1, 3, 'Customer Return (Defective) from Sale #TRANS-20260915-0033. Reason: damage', 'Liza Soberano', NULL, '2026-09-14 23:15:51', 'PENDING', NULL, NULL, NULL, NULL, 33),
(5, 6, 3, 4, 'DAMAGED', 'Miguel Olinares', NULL, '2026-09-18 08:52:44', 'PENDING', NULL, NULL, NULL, NULL, NULL),
(6, 15, 1, 1, 'Damage', 'Miguel Olinares', 'Miguel Olinares', '2026-09-27 01:52:19', 'APPROVED', 'Jhiro Dela Cruz', '09814379134', 'Honda NUO123', NULL, NULL),
(7, 12, 1, 2, 'Returned during PO delivery: (PO PO-20260927-0003) Nike Jordan Hydro 11, 9 US / Silver, SKU NIK-JOHY-9-SILV-0011, barcode 35173691491 Reason: wrong item', 'John Doe', NULL, '2026-09-27 07:16:58', 'PENDING', 'Jhiro Holland', NULL, NULL, 7, NULL),
(8, 11, 1, 10, 'Returned during PO delivery: (PO PO-20260927-0003) Nike Jordan Hydro 4, 9 US / Industrial Blue, SKU NIK-JOHY-9-INBL-0010, barcode 89907352631 Reason: wrong item', 'John Doe', NULL, '2026-09-27 07:16:58', 'PENDING', 'Jhiro Holland', NULL, NULL, 8, NULL),
(9, 15, 1, 1, '[Supplier Defect] Damaged Product Note: [SUPPLIER_DEFECT] staff from Damage Activity Number 092726-0098', 'John Doe', NULL, '2026-09-27 09:00:11', 'PENDING', NULL, NULL, NULL, NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `sales`
--

CREATE TABLE `sales` (
  `Sale_ID` int(11) NOT NULL,
  `Transaction_Number` varchar(50) NOT NULL,
  `Customer_ID` int(11) DEFAULT NULL,
  `User_ID` int(11) DEFAULT NULL,
  `Subtotal` decimal(12,2) NOT NULL,
  `Amount_Paid` decimal(12,2) NOT NULL,
  `Change_Amount` decimal(10,2) GENERATED ALWAYS AS (`Amount_Paid` - `Total`) STORED,
  `is_Online` enum('Yes','No') NOT NULL DEFAULT 'No',
  `Payment_Method` enum('CASH','GCASH','UnionBank','PayMaya') NOT NULL,
  `Reference_Number` varchar(255) DEFAULT NULL,
  `Drawer_ID` int(11) DEFAULT NULL,
  `Sale_Date` timestamp NOT NULL DEFAULT current_timestamp(),
  `Status` varchar(50) DEFAULT NULL,
  `Discount` decimal(10,2) DEFAULT 0.00,
  `Discount_Type` enum('PERCENT','FIXED') DEFAULT 'FIXED',
  `Discount_Amount` decimal(10,2) DEFAULT 0.00,
  `Promo_Discount` decimal(10,2) DEFAULT 0.00,
  `Total` decimal(10,2) DEFAULT 0.00,
  `Rider_Name` varchar(255) DEFAULT NULL,
  `Rider_Contact` varchar(50) DEFAULT NULL,
  `Rider_Vehicle` varchar(100) DEFAULT NULL,
  `Est_Delivery_Time` datetime DEFAULT NULL,
  `Delivery_Notes` text DEFAULT NULL,
  `Order_Source` varchar(100) DEFAULT NULL,
  `Shipping_Fee` decimal(10,2) DEFAULT 0.00,
  `Points_Redeemed` int(11) DEFAULT 0,
  `Handled_By` int(11) DEFAULT NULL,
  `Handled_Date` timestamp NULL DEFAULT NULL,
  `Out_For_Delivery_Email_Sent` tinyint(1) NOT NULL DEFAULT 0,
  `Promo_Breakdown` text DEFAULT NULL,
  `Payment_Verified_At` timestamp NULL DEFAULT NULL,
  `Revenue_Date` timestamp GENERATED ALWAYS AS (`Payment_Verified_At`) VIRTUAL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `sales`
--

INSERT INTO `sales` (`Sale_ID`, `Transaction_Number`, `Customer_ID`, `User_ID`, `Subtotal`, `Amount_Paid`, `is_Online`, `Payment_Method`, `Reference_Number`, `Drawer_ID`, `Sale_Date`, `Status`, `Discount`, `Discount_Type`, `Discount_Amount`, `Promo_Discount`, `Total`, `Rider_Name`, `Rider_Contact`, `Rider_Vehicle`, `Est_Delivery_Time`, `Delivery_Notes`, `Order_Source`, `Shipping_Fee`, `Points_Redeemed`, `Handled_By`, `Handled_Date`, `Out_For_Delivery_Email_Sent`, `Promo_Breakdown`, `Payment_Verified_At`) VALUES
(1, 'TRANS-20260911-0001', 19, 8, 3800.00, 3800.00, 'Yes', 'GCASH', 'uploads/payments/6aa2eec59bee9_ca44426d639d4e66b9a6e256969760d6.png', NULL, '2026-09-10 17:54:13', 'Payment Verified', 0.00, 'FIXED', 0.00, 0.00, 3800.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-10 17:55:52', 0, NULL, NULL),
(2, 'TRANS-20260911-0002', NULL, 8, 1500.00, 1500.00, 'No', 'CASH', '', NULL, '2026-09-10 17:56:20', 'EXCHANGED', 0.00, 'FIXED', 0.00, 0.00, 1500.00, NULL, NULL, NULL, NULL, NULL, NULL, 0.00, 0, NULL, NULL, 0, NULL, NULL),
(3, 'TRANS-20260912-0003', 19, 8, 4600.00, 4600.00, 'Yes', 'GCASH', 'uploads/payments/6aa4c581547a4_3a6933d1de024d4f9c9dd27b5153a82a.png', NULL, '2026-09-12 03:22:41', 'Completed', 0.00, 'FIXED', 0.00, 0.00, 4600.00, 'Jhiro Holland', '09881737613', 'N02Y728', '2026-09-12 23:11:00', NULL, 'Customer Website', 100.00, 0, 8, '2026-09-12 03:25:20', 1, NULL, NULL),
(4, 'TRANS-20260914-0004', 19, NULL, 3800.00, 3800.00, 'Yes', 'GCASH', 'uploads/payments/6aa6c99c04d22_ca44426d639d4e66b9a6e256969760d6.png', NULL, '2026-09-13 16:04:44', 'Payment Verification', 0.00, 'FIXED', 0.00, 0.00, 3800.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, NULL, NULL, 0, '[]', NULL),
(5, 'TRANS-20260914-0005', 20, NULL, 4600.00, 4600.00, 'Yes', 'GCASH', 'uploads/payments/6aa758e7ebf81_IMG0607.jpeg', NULL, '2026-09-14 02:16:07', 'Payment Verification', 0.00, 'FIXED', 0.00, 0.00, 4600.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, NULL, NULL, 0, '[]', NULL),
(6, 'TRANS-20260914-0006', 21, NULL, 4600.00, 4600.00, 'Yes', 'GCASH', 'uploads/payments/6aa778bed18f2_inbound7145724710782341754.jpg', NULL, '2026-09-14 04:31:58', 'Payment Verification', 0.00, 'FIXED', 0.00, 0.00, 4600.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, NULL, NULL, 0, '[]', NULL),
(7, 'TRANS-20260914-0007', 19, NULL, 2000.00, 2000.00, 'Yes', 'GCASH', 'uploads/payments/6aa7938999f35_inbound1054814871932763234.jpg', NULL, '2026-09-14 06:26:17', 'Payment Verification', 0.00, 'FIXED', 0.00, 0.00, 2000.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, NULL, NULL, 0, '[]', NULL),
(8, 'TRANS-20260914-0008', 23, 8, 6800.00, 5300.00, 'Yes', 'GCASH', 'uploads/payments/6aa7951fecd3e_IMG5258.jpeg', NULL, '2026-09-14 06:33:03', 'Delivered', 0.00, 'FIXED', 0.00, 1500.00, 5300.00, 'Jhon Alejandro', '09813765291', 'Honda Click ABC-123', '2026-09-14 22:00:00', NULL, 'Customer Website', 120.00, 0, 8, '2026-09-14 13:58:15', 1, '[{\"promo_id\":8,\"promo_name\":\"B1T1\",\"promo_type\":\"B1T1\",\"discount\":1500,\"free_qty\":1}]', NULL),
(9, 'TRANS-20260914-0009', 25, 8, 4795.00, 4795.00, 'Yes', 'GCASH', 'uploads/payments/6aa798b0d41ed_inbound6468934645910817685.jpg', NULL, '2026-09-14 06:48:16', 'Completed', 0.00, 'FIXED', 0.00, 0.00, 4795.00, 'Roberto Mondragon', '09126728199', 'Honda Click ABC-123', '2026-09-14 14:50:00', NULL, 'Customer Website', 120.00, 0, 8, '2026-09-14 06:50:29', 1, '[]', NULL),
(10, 'TRANS-20260914-0010', 25, NULL, 52745.00, 52745.00, 'Yes', 'GCASH', 'uploads/payments/6aa79a137d91e_inbound7947104458301199941.jpg', NULL, '2026-09-14 06:54:11', 'CANCELLED', 0.00, 'FIXED', 0.00, 0.00, 52745.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-14 14:21:53', 0, '[]', NULL),
(11, 'TRANS-20260914-0011', 27, NULL, 3800.00, 3800.00, 'Yes', 'GCASH', 'uploads/payments/6aa79b5422b7f_321240.jpg', NULL, '2026-09-14 06:59:32', 'CANCELLED', 0.00, 'FIXED', 0.00, 0.00, 3800.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-14 14:20:51', 0, '[]', NULL),
(12, 'TRANS-20260914-0012', 29, 8, 4600.00, 4600.00, 'Yes', 'GCASH', 'uploads/payments/6aa79ed0b586a_1000043250.jpg', NULL, '2026-09-14 07:14:24', 'Payment Verified', 0.00, 'FIXED', 0.00, 0.00, 4600.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-14 07:15:32', 0, '[]', NULL),
(13, 'TRANS-20260914-0013', 31, 8, 7600.00, 7600.00, 'Yes', 'GCASH', 'uploads/payments/6aa7a21fd39ef_inbound5561088200198142899.jpg', NULL, '2026-09-14 07:28:31', 'Delivered', 0.00, 'FIXED', 0.00, 0.00, 7600.00, 'Ronnel Buendia', '09788109212', 'Honda Click ABC-123', '2026-09-14 16:31:00', NULL, 'Customer Website', 120.00, 0, 8, '2026-09-14 07:32:15', 1, '[]', NULL),
(14, 'TRANS-20260914-0014', 30, 8, 7600.00, 7600.00, 'Yes', 'GCASH', 'uploads/payments/6aa7a266bf3c0_IMG0559.jpeg', NULL, '2026-09-14 07:29:42', 'Delivered', 0.00, 'FIXED', 0.00, 0.00, 7600.00, 'Ronnel Buendia', '09745321809', 'Honda Click ABC-123', '2026-09-14 15:31:00', NULL, 'Customer Website', 120.00, 0, 8, '2026-09-14 07:32:11', 1, '[]', NULL),
(15, 'TRANS-20260914-0015', 33, 8, 8590.00, 8590.00, 'Yes', 'GCASH', 'uploads/payments/6aa7a7eb95986_IMG0847.jpeg', NULL, '2026-09-14 07:53:15', 'Payment Verified', 0.00, 'FIXED', 0.00, 0.00, 8590.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-14 07:53:43', 0, '[]', NULL),
(16, 'TRANS-20260914-0016', 34, 8, 4295.00, 4295.00, 'Yes', 'GCASH', 'uploads/payments/6aa7a87801732_inbound2909763116641373260.jpg', NULL, '2026-09-14 07:55:36', 'Preparing to Ship', 0.00, 'FIXED', 0.00, 0.00, 4295.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-14 07:56:18', 0, '[]', NULL),
(17, 'TRANS-20260914-0017', 35, NULL, 2600.00, 2600.00, 'Yes', 'GCASH', 'uploads/payments/6aa7a8ed0d857_71ffca09b8784daba5ca110617b19c841all5588.jpg', NULL, '2026-09-14 07:57:33', 'CANCELLED', 0.00, 'FIXED', 0.00, 0.00, 2600.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-14 13:37:52', 0, '[]', NULL),
(18, 'TRANS-20260914-0018', 36, 8, 4295.00, 4295.00, 'Yes', 'GCASH', 'uploads/payments/6aa7aeb25702f_inbound6999543311961403527.jpg', NULL, '2026-09-14 08:22:10', 'Preparing to Ship', 0.00, 'FIXED', 0.00, 0.00, 4295.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-14 08:22:42', 0, '[]', NULL),
(19, 'TRANS-20260914-0019', 37, 8, 8895.00, 8895.00, 'Yes', 'GCASH', 'uploads/payments/6aa7afaed1c5d_71ffca09b8784daba5ca110617b19c841all5580.jpg', NULL, '2026-09-14 08:26:22', 'Payment Verified', 0.00, 'FIXED', 0.00, 0.00, 8895.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-14 08:27:01', 0, '[]', NULL),
(20, 'TRANS-20260914-0020', 38, 8, 2600.00, 2600.00, 'Yes', 'GCASH', 'uploads/payments/6aa7b7ca780a8_IMG0863.jpeg', NULL, '2026-09-14 09:00:58', 'Delivered', 0.00, 'FIXED', 0.00, 0.00, 2600.00, 'Roberto Mondragon', '09788109212', 'Honda Click ABC-123', '2026-09-14 17:07:00', NULL, 'Customer Website', 80.00, 0, 8, '2026-09-14 09:07:43', 1, '[]', NULL),
(21, 'TRANS-20260914-0021', 39, 8, 4295.00, 4295.00, 'Yes', 'GCASH', 'uploads/payments/6aa7b85a900f2_71ffca09b8784daba5ca110617b19c841all5580.jpg', NULL, '2026-09-14 09:03:22', 'Delivered', 0.00, 'FIXED', 0.00, 0.00, 4295.00, 'Roberto Mondragon', '09813765291', 'Honda Click ABC-123', '2026-09-14 17:06:00', NULL, 'Customer Website', 120.00, 0, 8, '2026-09-14 09:06:55', 1, '[]', NULL),
(22, 'TRANS-20260914-0022', 41, 8, 2000.00, 2000.00, 'Yes', 'GCASH', 'uploads/payments/6aa80373d04d8_inbound5034717585941571518.png', NULL, '2026-09-14 14:23:47', 'Payment Verified', 0.00, 'FIXED', 0.00, 0.00, 2000.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-14 14:24:20', 0, '[]', NULL),
(23, 'TRANS-20260914-0023', 19, NULL, 9590.00, 9590.00, 'Yes', 'GCASH', 'uploads/payments/6aa80737d3a64_71ffca09b8784daba5ca110617b19c841all5588.jpg', NULL, '2026-09-14 14:39:51', 'CANCELLED', 0.00, 'FIXED', 0.00, 0.00, 9590.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-14 14:40:18', 0, '[]', NULL),
(24, 'TRANS-20260914-0024', 42, 8, 3800.00, 3800.00, 'Yes', 'GCASH', 'uploads/payments/6aa80c4118ece_inbound5850463703276138561.jpg', NULL, '2026-09-14 15:01:21', 'Payment Verified', 0.00, 'FIXED', 0.00, 0.00, 3800.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-14 15:02:04', 0, '[]', NULL),
(25, 'TRANS-20260915-0025', 19, NULL, 4795.00, 4795.00, 'Yes', 'GCASH', 'uploads/payments/6aa81afba5b9c_71ffca09b8784daba5ca110617b19c841all5588.jpg', NULL, '2026-09-14 16:04:11', 'Payment Verification', 0.00, 'FIXED', 0.00, 0.00, 4795.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, NULL, NULL, 0, '[]', NULL),
(26, 'TRANS-20260915-0026', 19, 8, 11995.00, 8395.00, 'Yes', 'GCASH', 'uploads/payments/6aa81daead3a6_71ffca09b8784daba5ca110617b19c841all5588.jpg', NULL, '2026-09-14 16:15:42', 'Payment Verified', 0.00, 'FIXED', 0.00, 3600.00, 8395.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-14 16:16:17', 0, '[{\"promo_id\":11,\"promo_name\":\"BTT1\",\"promo_type\":\"B1T1\",\"discount\":3600,\"free_qty\":1}]', NULL),
(27, 'TRANS-20260915-0027', 19, 8, 3000.00, 1500.00, 'Yes', 'GCASH', 'uploads/payments/6aa81e632e806_71ffca09b8784daba5ca110617b19c841all5588.jpg', NULL, '2026-09-14 16:18:43', 'Payment Verified', 0.00, 'FIXED', 0.00, 1500.00, 1500.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-27 18:10:55', 0, '[{\"promo_id\":8,\"promo_name\":\"B1T1\",\"promo_type\":\"B1T1\",\"discount\":1500,\"free_qty\":1}]', '2026-09-27 18:10:55'),
(28, 'TRANS-20260915-0028', 22, NULL, 3000.00, 1500.00, 'Yes', 'GCASH', 'uploads/payments/6aa81f69bce5b_20260914174059.jpg', NULL, '2026-09-14 16:23:05', 'Payment Verification', 0.00, 'FIXED', 0.00, 1500.00, 1500.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, NULL, NULL, 0, '[{\"promo_id\":11,\"promo_name\":\"BTT1\",\"promo_type\":\"B1T1\",\"discount\":1500,\"free_qty\":1}]', NULL),
(29, 'TRANS-20260915-0029', 16, 8, 3800.00, 3800.00, 'Yes', 'GCASH', 'uploads/payments/6aa821fadf82d_84197c871b5744be93dd25e7fee83a69.jpg', NULL, '2026-09-14 16:34:02', 'Out for Delivery', 0.00, 'FIXED', 0.00, 0.00, 3800.00, 'Augustus Bartolome', '09813765291', 'Honda Click ABC-123', '2026-09-27 19:41:00', '', 'Customer Website', 120.00, 0, 8, '2026-09-27 12:10:22', 1, '[]', '2026-09-26 10:04:44'),
(30, 'TRANS-20260915-0030', 19, NULL, 1500.00, 1500.00, 'Yes', 'GCASH', 'uploads/payments/6aa826e629cef_71ffca09b8784daba5ca110617b19c841all5588.jpg', NULL, '2026-09-14 16:55:02', 'Payment Verification', 0.00, 'FIXED', 0.00, 0.00, 1500.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, NULL, NULL, 0, '[]', NULL),
(31, 'TRANS-20260915-0031', 22, NULL, 3000.00, 1500.00, 'Yes', 'GCASH', 'uploads/payments/6aa8278c416f1_Screenshot20260915002337SamsungInternet.jpg', NULL, '2026-09-14 16:57:48', 'Payment Verification', 0.00, 'FIXED', 0.00, 1500.00, 1500.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, NULL, NULL, 0, '[{\"promo_id\":11,\"promo_name\":\"BTT1\",\"promo_type\":\"B1T1\",\"discount\":1500,\"free_qty\":1}]', NULL),
(32, 'TRANS-20260915-0032', 19, NULL, 6000.00, 3000.00, 'Yes', 'GCASH', 'uploads/payments/6aa8292bd9c70_71ffca09b8784daba5ca110617b19c841all5588.jpg', NULL, '2026-09-14 17:04:43', 'Payment Verification', 0.00, 'FIXED', 0.00, 3000.00, 3000.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, NULL, NULL, 0, '[{\"promo_id\":11,\"promo_name\":\"BTT1\",\"promo_type\":\"B1T1\",\"discount\":3000,\"free_qty\":1}]', NULL),
(33, 'TRANS-20260915-0033', NULL, 8, 9000.00, 9000.00, 'No', 'CASH', '', NULL, '2026-09-14 23:15:22', 'EXCHANGED', 0.00, 'FIXED', 0.00, 0.00, 9000.00, NULL, NULL, NULL, NULL, NULL, NULL, 0.00, 0, NULL, NULL, 0, NULL, NULL),
(34, 'TRANS-20260915-0034', 44, NULL, 7200.00, 3600.00, 'Yes', 'GCASH', 'uploads/payments/6aa8aa48e6cad_8b56e450d20248b1ace7e002b0bf6e45.png', NULL, '2026-09-15 02:15:36', 'Payment Verification', 0.00, 'FIXED', 0.00, 3600.00, 3600.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, NULL, NULL, 0, '[{\"promo_id\":11,\"promo_name\":\"BTT1\",\"promo_type\":\"B1T1\",\"discount\":3600,\"free_qty\":1}]', NULL),
(35, 'TRANS-20260915-0035', 44, NULL, 8595.00, 8595.00, 'Yes', 'GCASH', 'uploads/payments/6aa8ad9f8ef4e_8b56e450d20248b1ace7e002b0bf6e45.png', NULL, '2026-09-15 02:29:51', 'Payment Verification', 0.00, 'FIXED', 0.00, 0.00, 8595.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, NULL, NULL, 0, '[]', NULL),
(36, 'TRANS-20260915-0036', 19, 8, 4795.00, 4795.00, 'Yes', 'GCASH', 'uploads/payments/b3a4c4c7757a5d75_limited_sale_nike_utility_powe_1729849048_273b1f6b_progressive.jpg', NULL, '2026-09-15 02:32:27', 'Preparing to Ship', 0.00, 'FIXED', 0.00, 0.00, 4795.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-15 02:47:27', 0, '[]', NULL),
(37, 'TRANS-20260915-0037', 46, NULL, 4600.00, 4600.00, 'Yes', 'GCASH', 'uploads/payments/6aa8d6602d879_84197c871b5744be93dd25e7fee83a69.jpg', NULL, '2026-09-15 05:23:44', 'Re-upload Proof of Payment', 0.00, 'FIXED', 0.00, 0.00, 4600.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-15 05:25:19', 0, '[]', NULL),
(38, 'TRANS-20260915-0038', NULL, 8, 1800.00, 1800.00, 'No', 'CASH', '', NULL, '2026-09-15 05:53:26', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 1800.00, NULL, NULL, NULL, NULL, NULL, NULL, 0.00, 0, NULL, NULL, 0, NULL, NULL),
(39, 'TRANS-20260915-0039', 46, 8, 4500.00, 4500.00, 'Yes', 'GCASH', 'uploads/payments/6aa8e648636a7_84197c871b5744be93dd25e7fee83a69.jpg', NULL, '2026-09-15 06:31:36', 'Preparing to Ship', 0.00, 'FIXED', 0.00, 0.00, 4500.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-27 12:07:03', 0, '[]', '2026-09-27 11:31:07'),
(40, 'TRANS-20260915-0040', 16, 8, 4795.00, 4795.00, 'Yes', 'GCASH', 'uploads/payments/6aa8f71117ee6_84197c871b5744be93dd25e7fee83a69.jpg', NULL, '2026-09-15 07:43:13', 'Payment Verified', 0.00, 'FIXED', 0.00, 0.00, 4795.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-15 07:43:50', 0, '[]', NULL),
(41, 'TRANS-20260915-0041', 16, 8, 4600.00, 4600.00, 'Yes', 'GCASH', 'uploads/payments/6aa8fde5a0027_84197c871b5744be93dd25e7fee83a69.jpg', NULL, '2026-09-15 08:12:21', 'Delivery Confirmation Pending', 0.00, 'FIXED', 0.00, 0.00, 4600.00, 'Ronnel Buendia', '09745321809', 'Honda Click ABC-123', '2026-09-18 13:11:00', NULL, 'Customer Website', 120.00, 0, 8, '2026-09-18 15:11:42', 1, '[]', NULL),
(42, 'TRANS-20260915-0042', NULL, 8, 3600.00, 3600.00, 'No', 'CASH', '', NULL, '2026-09-15 09:51:16', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 3600.00, NULL, NULL, NULL, NULL, NULL, NULL, 0.00, 0, NULL, NULL, 0, NULL, NULL),
(43, 'TRANS-20260916-0043', 48, 8, 7200.00, 7200.00, 'Yes', 'GCASH', 'uploads/payments/6aa9722ad7011_images.jpg', NULL, '2026-09-15 16:28:26', 'Preparing to Ship', 0.00, 'FIXED', 0.00, 0.00, 7200.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-26 10:03:14', 0, '[]', '2026-09-26 09:56:54'),
(44, 'TRANS-20260916-0044', 19, 8, 4295.00, 4295.00, 'Yes', 'GCASH', 'uploads/payments/6aaa0b3240c76_1.png', NULL, '2026-09-16 03:21:22', 'Payment Verified', 0.00, 'FIXED', 0.00, 0.00, 4295.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-16 03:21:45', 0, '[]', NULL),
(45, 'TRANS-20260918-0045', 19, 8, 4795.00, 4795.00, 'Yes', 'GCASH', 'uploads/payments/6aacf8e6cc75d_1.png', NULL, '2026-09-18 08:40:06', 'Preparing to Ship', 0.00, 'FIXED', 0.00, 0.00, 4795.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-26 09:55:22', 0, '[]', '2026-09-26 08:42:48'),
(46, 'TRANS-20260918-0046', 19, 8, 23975.00, 23975.00, 'Yes', 'GCASH', 'uploads/payments/6aacfd839dabb_1.png', NULL, '2026-09-18 08:59:47', 'Preparing to Ship', 0.00, 'FIXED', 0.00, 0.00, 23975.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-26 08:21:18', 0, '[]', NULL),
(47, 'TRANS-20260919-0047', 22, 8, 3000.00, 3000.00, 'Yes', 'GCASH', 'uploads/payments/6aae41c966bcc_ANCINE.jpg', NULL, '2026-09-19 08:03:21', 'Rider Assigned', 0.00, 'FIXED', 0.00, 0.00, 3000.00, 'Rome Bartolome', '09126728199', 'ABS-SCB 1200', '2026-09-30 19:51:00', '', 'Customer Website', 0.00, 0, 8, '2026-09-26 09:55:30', 0, '[]', '2026-09-26 08:20:36'),
(48, 'TRANS-20260919-0048', 55, 8, 12885.00, 12885.00, 'Yes', 'GCASH', 'uploads/payments/6aae44e3cf816_IMG2065.jpeg', NULL, '2026-09-19 08:16:35', 'Preparing to Ship', 0.00, 'FIXED', 0.00, 0.00, 12885.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-26 10:04:23', 0, '[]', '2026-09-26 08:18:47'),
(49, 'TRANS-20260919-0049', 54, 8, 72800.00, 72800.00, 'Yes', 'GCASH', 'uploads/payments/6aae4862a773c_1000000488.jpg', NULL, '2026-09-19 08:31:30', 'Payment Verified', 0.00, 'FIXED', 0.00, 0.00, 72800.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-26 07:48:21', 0, '[]', NULL),
(50, 'TRANS-20260919-0050', 16, 8, 3600.00, 3600.00, 'Yes', 'GCASH', 'uploads/payments/6aae49c7573e4_dummypayment.jpg', NULL, '2026-09-19 08:37:27', 'Payment Verified', 0.00, 'FIXED', 0.00, 0.00, 3600.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-26 07:54:56', 0, '[]', NULL),
(51, 'TRANS-20260919-0051', 54, 8, 19800.00, 19800.00, 'Yes', 'GCASH', 'uploads/payments/6aae4af681890_1000000488.jpg', NULL, '2026-09-19 08:42:30', 'Payment Verified', 0.00, 'FIXED', 0.00, 0.00, 19800.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-26 02:11:52', 0, '[]', NULL),
(52, 'TRANS-20260919-0052', 19, 8, 2700.00, 2700.00, 'Yes', 'GCASH', 'uploads/payments/376087700264f31dc2ca5bee0fa5b1c1.jpg', NULL, '2026-09-19 09:46:40', 'Payment Verified', 0.00, 'FIXED', 0.00, 0.00, 2700.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-21 16:15:48', 0, '[]', NULL),
(53, 'TRANS-20260919-0053', 19, 8, 3000.00, 3000.00, 'Yes', 'GCASH', 'uploads/payments/11fbe7067eb3e4f8240546819b34c0fd.jpg', NULL, '2026-09-19 10:09:40', 'Payment Verified', 0.00, 'FIXED', 0.00, 0.00, 3000.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-26 07:47:06', 0, '[]', NULL),
(54, 'TRANS-20260919-0054', 57, 8, 3000.00, 3000.00, 'Yes', 'GCASH', 'uploads/payments/760a685173214506a470d85622a63492.jpg', NULL, '2026-09-19 12:21:36', 'Payment Verified', 0.00, 'FIXED', 0.00, 0.00, 3000.00, NULL, NULL, NULL, NULL, NULL, 'Customer Website', 0.00, 0, 8, '2026-09-21 15:38:40', 0, '[]', NULL),
(55, 'TRANS-20260923-0055', 19, 8, 2500.00, 3000.00, 'No', 'CASH', '', NULL, '2026-09-23 03:40:31', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 2454.00, NULL, NULL, NULL, NULL, NULL, NULL, 0.00, 46, 8, '2026-09-23 03:40:31', 0, NULL, NULL),
(56, 'TRANS-20260923-0056', 19, 8, 2500.00, 3000.00, 'No', 'CASH', '', NULL, '2026-09-23 03:41:13', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 2476.00, NULL, NULL, NULL, NULL, NULL, NULL, 0.00, 24, 8, '2026-09-23 03:41:13', 0, NULL, NULL),
(57, 'TRANS-20260923-0057', 19, 8, 2500.00, 3000.00, 'No', 'CASH', '', NULL, '2026-09-23 03:45:35', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 2476.00, NULL, NULL, NULL, NULL, NULL, NULL, 0.00, 24, 8, '2026-09-23 03:45:35', 0, NULL, NULL),
(58, 'TRANS-20260927-0058', 17, 8, 3500.00, 3500.00, 'No', 'CASH', '', NULL, '2026-09-27 11:09:34', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 3500.00, NULL, NULL, NULL, NULL, NULL, NULL, 0.00, 0, 8, '2026-09-27 11:09:34', 0, NULL, NULL),
(59, 'TRANS-20260927-0059', NULL, 8, 3500.00, 4000.00, 'No', 'CASH', '', NULL, '2026-09-27 11:23:01', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 3500.00, NULL, NULL, NULL, NULL, NULL, NULL, 0.00, 0, 8, '2026-09-27 11:23:01', 0, NULL, NULL),
(60, 'TRANS-20260927-0060', NULL, 8, 3500.00, 3500.00, 'No', 'CASH', '', NULL, '2026-09-27 11:25:40', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 3500.00, NULL, NULL, NULL, NULL, NULL, NULL, 0.00, 0, 8, '2026-09-27 11:25:40', 0, NULL, NULL),
(61, 'TRANS-20260927-0061', 16, 8, 3000.00, 3000.00, 'No', 'UnionBank', '090909009090', NULL, '2026-09-27 11:55:24', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 3000.00, NULL, NULL, NULL, NULL, NULL, NULL, 0.00, 0, 8, '2026-09-27 11:55:24', 0, NULL, NULL),
(62, 'TRANS-20260927-0062', 17, 8, 2000.00, 2000.00, 'No', 'CASH', '', NULL, '2026-09-27 12:06:48', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 2000.00, NULL, NULL, NULL, NULL, NULL, NULL, 0.00, 0, 8, '2026-09-27 12:06:48', 0, NULL, NULL),
(63, 'TRANS-20260928-0063', NULL, 8, 5600.00, 5600.00, 'No', 'CASH', '', NULL, '2026-09-27 18:09:56', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 5600.00, NULL, NULL, NULL, NULL, NULL, NULL, 0.00, 0, 8, '2026-09-27 18:09:56', 0, NULL, NULL),
(64, 'TRANS-20260928-0064', 19, 8, 5600.00, 5600.00, 'No', 'CASH', '', NULL, '2026-09-27 20:11:52', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 5576.00, NULL, NULL, NULL, NULL, NULL, NULL, 0.00, 24, 8, '2026-09-27 20:11:52', 0, NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `sales_item`
--

CREATE TABLE `sales_item` (
  `Item_ID` int(11) NOT NULL,
  `Sale_ID` int(11) NOT NULL,
  `Variant_ID` int(11) NOT NULL,
  `Quantity` int(11) NOT NULL,
  `Price` decimal(10,2) NOT NULL,
  `Subtotal` decimal(12,2) GENERATED ALWAYS AS (`Quantity` * `Price`) STORED,
  `Status` enum('SOLD','EXCHANGED','RETURNED','VOIDED') DEFAULT 'SOLD',
  `Exchange_Date` timestamp NULL DEFAULT NULL,
  `Supplier_ID` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `sales_item`
--

INSERT INTO `sales_item` (`Item_ID`, `Sale_ID`, `Variant_ID`, `Quantity`, `Price`, `Status`, `Exchange_Date`, `Supplier_ID`) VALUES
(1, 1, 21, 1, 3800.00, 'SOLD', NULL, 1),
(2, 1, 7, 1, 0.00, 'SOLD', NULL, 1),
(3, 2, 8, 1, 1500.00, 'EXCHANGED', '2026-09-14 23:12:06', 1),
(4, 2, 7, 1, 0.00, 'SOLD', NULL, 1),
(5, 3, 19, 1, 4600.00, 'SOLD', NULL, 1),
(6, 3, 7, 1, 0.00, 'SOLD', NULL, 1),
(7, 4, 21, 1, 3800.00, 'SOLD', NULL, 1),
(8, 4, 7, 1, 0.00, 'SOLD', NULL, 1),
(9, 5, 19, 1, 4600.00, 'SOLD', NULL, 1),
(10, 5, 7, 1, 0.00, 'SOLD', NULL, 1),
(11, 6, 19, 1, 4600.00, 'SOLD', NULL, 1),
(12, 6, 7, 1, 0.00, 'SOLD', NULL, 1),
(13, 7, 3, 1, 2000.00, 'SOLD', NULL, 1),
(14, 7, 7, 1, 0.00, 'SOLD', NULL, 1),
(15, 8, 21, 1, 3800.00, 'SOLD', NULL, 1),
(16, 8, 8, 2, 1500.00, 'SOLD', NULL, 1),
(17, 8, 7, 3, 0.00, 'SOLD', NULL, 1),
(18, 9, 23, 1, 4795.00, 'SOLD', NULL, 4),
(19, 10, 23, 11, 4795.00, '', NULL, 4),
(20, 11, 21, 1, 3800.00, '', NULL, 1),
(21, 12, 19, 1, 4600.00, 'SOLD', NULL, 1),
(22, 13, 21, 2, 3800.00, 'SOLD', NULL, 1),
(23, 14, 21, 2, 3800.00, 'SOLD', NULL, 1),
(24, 15, 22, 2, 4295.00, 'SOLD', NULL, 5),
(25, 16, 22, 1, 4295.00, 'SOLD', NULL, 5),
(26, 17, 14, 1, 2600.00, '', NULL, 1),
(27, 18, 22, 1, 4295.00, 'SOLD', NULL, 5),
(28, 19, 19, 1, 4600.00, 'SOLD', NULL, 1),
(29, 19, 22, 1, 4295.00, 'SOLD', NULL, 5),
(30, 20, 14, 1, 2600.00, 'SOLD', NULL, 1),
(31, 21, 22, 1, 4295.00, 'SOLD', NULL, 5),
(32, 22, 2, 1, 2000.00, 'SOLD', NULL, 3),
(33, 23, 23, 2, 4795.00, '', NULL, 4),
(34, 24, 21, 1, 3800.00, 'SOLD', NULL, 1),
(35, 25, 23, 1, 4795.00, 'SOLD', NULL, 4),
(36, 26, 23, 1, 4795.00, 'SOLD', NULL, 4),
(37, 26, 15, 2, 3600.00, 'SOLD', NULL, 1),
(38, 27, 8, 2, 1500.00, 'SOLD', NULL, 1),
(39, 28, 8, 2, 1500.00, 'SOLD', NULL, 1),
(40, 29, 21, 1, 3800.00, 'SOLD', NULL, 1),
(41, 30, 8, 1, 1500.00, 'SOLD', NULL, 1),
(42, 31, 8, 2, 1500.00, 'SOLD', NULL, 1),
(43, 32, 13, 2, 3000.00, 'SOLD', NULL, 3),
(44, 33, 13, 3, 3000.00, 'EXCHANGED', '2026-09-14 23:16:09', 1),
(45, 34, 15, 2, 3600.00, 'SOLD', NULL, 1),
(46, 35, 23, 1, 4795.00, 'SOLD', NULL, 4),
(47, 35, 21, 1, 3800.00, 'SOLD', NULL, 1),
(48, 36, 23, 1, 4795.00, 'SOLD', NULL, 4),
(49, 37, 19, 1, 4600.00, 'SOLD', NULL, 1),
(50, 38, 12, 1, 1800.00, 'SOLD', NULL, 1),
(51, 39, 17, 1, 4500.00, 'SOLD', NULL, 1),
(52, 40, 23, 1, 4795.00, 'SOLD', NULL, 4),
(53, 41, 19, 1, 4600.00, 'SOLD', NULL, 1),
(54, 42, 24, 1, 3600.00, 'SOLD', NULL, 1),
(55, 43, 14, 1, 2600.00, 'SOLD', NULL, 1),
(56, 43, 19, 1, 4600.00, 'SOLD', NULL, 1),
(57, 44, 22, 1, 4295.00, 'SOLD', NULL, 5),
(58, 45, 23, 1, 4795.00, 'SOLD', NULL, 4),
(59, 46, 23, 5, 4795.00, 'SOLD', NULL, 4),
(60, 47, 13, 1, 3000.00, 'SOLD', NULL, 1),
(61, 48, 22, 3, 4295.00, 'SOLD', NULL, 5),
(62, 49, 12, 9, 1800.00, 'SOLD', NULL, 1),
(63, 49, 11, 10, 1500.00, 'SOLD', NULL, 1),
(64, 49, 24, 9, 3600.00, 'SOLD', NULL, 1),
(65, 49, 19, 2, 4600.00, 'SOLD', NULL, 1),
(66, 50, 15, 1, 3600.00, 'SOLD', NULL, 1),
(67, 51, 15, 3, 3600.00, 'SOLD', NULL, 1),
(68, 51, 16, 1, 4500.00, 'SOLD', NULL, 1),
(69, 51, 17, 1, 4500.00, 'SOLD', NULL, 1),
(70, 52, 10, 1, 2700.00, 'SOLD', NULL, 1),
(71, 53, 13, 1, 3000.00, 'SOLD', NULL, 1),
(72, 54, 13, 1, 3000.00, 'SOLD', NULL, 1),
(73, 55, 6, 1, 2500.00, 'SOLD', NULL, 3),
(74, 56, 6, 1, 2500.00, 'SOLD', NULL, 3),
(75, 57, 6, 1, 2500.00, 'SOLD', NULL, 3),
(76, 58, 6, 1, 3500.00, 'SOLD', NULL, 3),
(77, 58, 7, 1, 0.00, 'SOLD', NULL, 1),
(78, 59, 6, 1, 3500.00, 'SOLD', NULL, 3),
(79, 59, 7, 1, 0.00, 'SOLD', NULL, 1),
(80, 60, 6, 1, 3500.00, 'SOLD', NULL, 3),
(81, 60, 7, 1, 0.00, 'SOLD', NULL, 1),
(82, 61, 13, 1, 3000.00, 'SOLD', NULL, 1),
(83, 61, 7, 1, 0.00, 'SOLD', NULL, 1),
(84, 62, 2, 1, 2000.00, 'SOLD', NULL, 3),
(85, 62, 7, 1, 0.00, 'SOLD', NULL, 1),
(86, 63, 15, 1, 5600.00, 'SOLD', NULL, 1),
(87, 63, 7, 1, 0.00, 'SOLD', NULL, 1),
(88, 64, 15, 1, 5600.00, 'SOLD', NULL, 1),
(89, 64, 7, 1, 0.00, 'SOLD', NULL, 1);

-- --------------------------------------------------------

--
-- Table structure for table `settings`
--

CREATE TABLE `settings` (
  `id` int(11) NOT NULL,
  `store_name` varchar(255) DEFAULT 'KICKS ON THE SOUTH',
  `store_address` varchar(255) DEFAULT 'South City',
  `store_contact` varchar(50) DEFAULT '09XX-XXX-XXXX',
  `theme` varchar(20) DEFAULT 'light',
  `receipt_header` text DEFAULT NULL,
  `receipt_footer` text DEFAULT NULL,
  `payment_qr_image` varchar(255) DEFAULT NULL,
  `gcash_qr_image` varchar(255) DEFAULT NULL,
  `maya_qr_image` varchar(255) DEFAULT NULL,
  `payment_account_name` varchar(255) DEFAULT NULL,
  `payment_account_number` varchar(50) DEFAULT NULL,
  `gcash_account_name` varchar(255) DEFAULT NULL,
  `gcash_account_number` varchar(50) DEFAULT NULL,
  `maya_account_name` varchar(255) DEFAULT NULL,
  `maya_account_number` varchar(50) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `settings`
--

INSERT INTO `settings` (`id`, `store_name`, `store_address`, `store_contact`, `theme`, `receipt_header`, `receipt_footer`, `payment_qr_image`, `gcash_qr_image`, `maya_qr_image`, `payment_account_name`, `payment_account_number`, `gcash_account_name`, `gcash_account_number`, `maya_account_name`, `maya_account_number`) VALUES
(1, 'KICKS ON THE SOUTH', 'Phase 3 Block 16 Lot 34, Southville 3, Poblacion, Muntinlupa, 1776 Metro Manila', '0929 976 4160', 'dark', 'Premium Sneakers & Streetwear', 'Thank you for shopping!\r\n-- For recording purposes only. --\r\n-- NO TAX CLAIMS. --', NULL, 'uploads/payment/qr_gcash_1789062821_536.png', NULL, 'Kicks on the South Official', '09310987228', 'Francine Mei Obis', '09310987228', '', '');

-- --------------------------------------------------------

--
-- Table structure for table `sizes`
--

CREATE TABLE `sizes` (
  `Size_ID` int(11) NOT NULL,
  `Size` varchar(20) NOT NULL,
  `Size_Unit` enum('US','EU') NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `sizes`
--

INSERT INTO `sizes` (`Size_ID`, `Size`, `Size_Unit`) VALUES
(3, '10', 'US'),
(4, '8', 'US'),
(2, '9', 'US'),
(1, 'One Size', 'US'),
(7, 'XL', 'US');

-- --------------------------------------------------------

--
-- Table structure for table `stock_audit_details`
--

CREATE TABLE `stock_audit_details` (
  `audit_detail_id` int(11) NOT NULL,
  `audit_id` int(11) NOT NULL,
  `Inventory_ID` int(11) NOT NULL,
  `system_quantity` int(11) NOT NULL,
  `physical_quantity` int(11) NOT NULL,
  `discrepancy` int(11) DEFAULT NULL,
  `remarks` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `store_otp`
--

CREATE TABLE `store_otp` (
  `id` int(11) NOT NULL,
  `email` varchar(200) NOT NULL,
  `purpose` varchar(20) NOT NULL,
  `otp_hash` varchar(255) NOT NULL,
  `attempts` int(11) NOT NULL DEFAULT 0,
  `verified` tinyint(1) NOT NULL DEFAULT 0,
  `used` tinyint(1) NOT NULL DEFAULT 0,
  `expires_at` datetime NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `store_otp`
--

INSERT INTO `store_otp` (`id`, `email`, `purpose`, `otp_hash`, `attempts`, `verified`, `used`, `expires_at`, `created_at`) VALUES
(1, 'rclucban05@gmail.com', 'signup', '$2y$10$ZE1n1oFLNL3xIpTxpyWZq.tH/EMCQ.KEjDknRKYJ1aVDX/VY0uVda', 0, 1, 1, '2026-09-19 16:17:06', '2026-09-19 16:07:06'),
(2, 'jblobrico02@gmail.com', 'signup', '$2y$10$j91KHx99javj5CRCibmC2O5N0ggTxBNmDU17k6vB3Ir7Nx02t9f5K', 0, 1, 1, '2026-09-19 16:20:32', '2026-09-19 16:10:32'),
(3, 'xxx.nishimura@gmail.com', 'forgot', '$2y$10$3Y3cXLrwLU.QE.PkCEixiOcAoohes9Zb44LnDMwad3haV9Bj5uALa', 0, 0, 1, '2026-09-19 16:25:37', '2026-09-19 16:15:37'),
(4, 'hsdvjgfird@gmail.com', 'signup', '$2y$10$ahdVRjx.Jn8ML7.yiirfK.MLc9uaqggPC5AwYKpgqTogDiCy2u8Le', 1, 0, 0, '2026-09-19 16:28:02', '2026-09-19 16:18:02'),
(5, 'xyryllemnhatiga@gmail.com', 'signup', '$2y$10$o.bcHPgGfFMPXurUS3HgCu.CWGHMjiMW/Mog4rLUEU..Pjj0mJbGe', 0, 0, 0, '2026-09-19 16:32:21', '2026-09-19 16:22:21'),
(6, 'xxx.nishimura@gmail.com', 'forgot', '$2y$10$MdIu.v70wHRQLxWAyEG3vu0NuU.XB4HGHPyqAI4Mk0MuOZeJ2XhUi', 0, 0, 0, '2026-09-19 16:37:32', '2026-09-19 16:27:32'),
(7, 'xyryllematiga@gmail.com', 'forgot', '$2y$10$m18AmgUMuH.apRiXvB.qDuNODl/eKScCAxOKYuyAIz6uKKmfaYPFq', 0, 0, 0, '2026-09-19 16:37:48', '2026-09-19 16:27:48'),
(8, 'ggaga@gmail.com', 'signup', '$2y$10$Jk5gD8DClm8Mwd3yKD9lcOxdtY4NdecpBA/yKgVhxFdSmGO4Aayam', 0, 0, 0, '2026-09-19 16:38:34', '2026-09-19 16:28:34'),
(9, 'hahahahah@gmail.com', 'signup', '$2y$10$tJqeGhdrXlL/Cxsdv2qxOu3ddqjRUCYCm35tQO8UUnn3prpQnubUq', 0, 0, 0, '2026-09-19 16:39:06', '2026-09-19 16:29:06'),
(10, '10cineeeee@gmail.com', 'forgot', '$2y$10$kr3B7EBoIsNbLgbAXf1SOeHLyODOeHe33jUh/vF/xJYCfukoQ312W', 0, 0, 0, '2026-09-19 16:40:11', '2026-09-19 16:30:11'),
(11, 'jblobrico02@gmail.com', 'forgot', '$2y$10$JyXNYbZu6w5fxWvDeJy6Musb5G8l.XIEluGY81WYT/bLb3N1iWoJe', 0, 0, 0, '2026-09-19 17:14:14', '2026-09-19 17:04:14'),
(12, 'ares167943@gmail.com', 'forgot', '$2y$10$FEs2xlKbgkD5XnR3fFuYY.EdkCFeSbOP.kcwFDKXPkh8SHQsQ0DwS', 0, 0, 0, '2026-09-19 17:17:53', '2026-09-19 17:07:53'),
(13, 'hello@gmail.com', 'signup', '$2y$10$feiFMe4qWZMI.TpZjaTziueZA8RilrqeakdfKR5bve3WtBmNxJZnC', 3, 0, 0, '2026-09-19 17:57:58', '2026-09-19 17:47:58'),
(14, '10franceeeee@gmail.com', 'email_change', '$2y$10$V7hiYg8WA9uB2ablC9nEVe9Z/Bx6Jqx0H1EvdgJcSfQhjGGmtnqxy', 0, 1, 1, '2026-09-19 18:36:54', '2026-09-19 18:26:54'),
(15, '10franceeee@gmail.com', 'email_change', '$2y$10$.H2S8kQXcpR9BsJ.Z53FruWHTGm.L1pqJ3H94vnp43mvXfqQZ3kx.', 5, 0, 0, '2026-09-19 19:05:53', '2026-09-19 18:55:53'),
(16, '10cineeeeee@gmail.com', 'email_change', '$2y$10$.ctrCc7.Y8Av6kKgIm/jiu.LwaTTHCYssiCr60LgbXOPeauug/w3e', 5, 0, 0, '2026-09-19 19:13:07', '2026-09-19 19:03:07'),
(17, 'camilleguirre49@gmail.com', 'signup', '$2y$10$UQWpex4/N05j0xMzLRI7DOLaqN387K.pRoN342SCYyoYjmm17BczW', 0, 1, 1, '2026-09-19 19:44:44', '2026-09-19 19:34:44'),
(18, 'andrevictoria829@gmail.com', 'signup', '$2y$10$SsYKb.j7o5MZ1WhqsWwFOuGfIAPvpSFUj3OesGwRTXXErZl2wdEC6', 0, 1, 1, '2026-09-20 19:01:28', '2026-09-20 18:51:28'),
(19, 'xyairelsnmtg@gmail.com', 'forgot', '$2y$10$cuBxXrMTWOIpAssjFiHfYeoAZ9563k9qJPP8P4od/AvGMsTcShfze', 0, 1, 1, '2026-09-22 15:07:09', '2026-09-22 14:57:09');

-- --------------------------------------------------------

--
-- Table structure for table `store_reviews`
--

CREATE TABLE `store_reviews` (
  `Review_ID` int(11) NOT NULL,
  `customer_name` varchar(100) NOT NULL,
  `rating` tinyint(4) NOT NULL DEFAULT 5,
  `comment` text NOT NULL,
  `image_url` varchar(255) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `store_reviews`
--

INSERT INTO `store_reviews` (`Review_ID`, `customer_name`, `rating`, `comment`, `image_url`, `is_active`, `created_at`) VALUES
(1, 'Mika Santos', 5, 'Fast checkout and the sneakers arrived in perfect condition.', '', 1, '2026-09-07 23:00:32'),
(2, 'Jared Cruz', 5, 'The whole ordering experience felt premium from start to finish.', '', 1, '2026-09-07 23:00:32'),
(3, 'Liza Reyes', 5, 'Great quality and super easy to track my order.', '', 1, '2026-09-07 23:00:32');

-- --------------------------------------------------------

--
-- Table structure for table `supplier`
--

CREATE TABLE `supplier` (
  `Supplier_ID` int(11) NOT NULL,
  `Supplier_Name` varchar(50) NOT NULL,
  `Contact_Number` varchar(15) DEFAULT NULL,
  `Email` varchar(255) DEFAULT NULL,
  `Address` text DEFAULT NULL,
  `Is_Active` tinyint(1) NOT NULL DEFAULT 1,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `supplier`
--

INSERT INTO `supplier` (`Supplier_ID`, `Supplier_Name`, `Contact_Number`, `Email`, `Address`, `Is_Active`, `Created_At`) VALUES
(1, 'Shoe Factory', '0987654321', '10cineeeee@gmail.com', 'Las Pinas City', 1, '2026-02-09 14:43:48'),
(3, 'Biel\'s Factory', '09876543219', 'biel@gmail.com', 'Poblacion Muntinlupa city', 1, '2026-06-01 04:43:46'),
(4, 'Helen Ombuga', '09627347131', 'h@gmail.com', 'Blk 19 Lot 10 Saint Anthony Street, Maligaya Compound, Quezon City', 1, '2026-08-19 13:02:22'),
(5, 'Vito Ocampo', '09766781209', 'vito@gmail.com', 'Marikina City', 1, '2026-08-20 04:53:02'),
(6, 'scotty', '09533128407', 'biancatuazon2004@gmail.com', 'lot 1 block 3 corner Puerto Azul street Camella Homes IV, Poblacion Muntinlupa', 1, '2026-09-18 08:17:33');

-- --------------------------------------------------------

--
-- Table structure for table `supplier_inventory`
--

CREATE TABLE `supplier_inventory` (
  `id` int(11) NOT NULL,
  `Variant_ID` int(11) NOT NULL,
  `Supplier_ID` int(11) NOT NULL,
  `Quantity` int(11) NOT NULL DEFAULT 0,
  `Last_Updated` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `supplier_inventory`
--

INSERT INTO `supplier_inventory` (`id`, `Variant_ID`, `Supplier_ID`, `Quantity`, `Last_Updated`) VALUES
(1, 1, 3, 2, '2026-09-14 23:12:06'),
(2, 2, 3, 0, '2026-09-27 12:06:48'),
(3, 3, 1, 0, '2026-09-14 06:26:17'),
(4, 4, 1, 3, '2026-09-10 07:19:27'),
(5, 5, 4, 3, '2026-09-10 07:19:27'),
(6, 6, 3, 0, '2026-09-27 11:25:40'),
(7, 7, 1, 2, '2026-09-27 20:11:52'),
(8, 8, 1, 0, '2026-09-14 16:57:48'),
(9, 9, 1, 11, '2026-09-10 07:19:27'),
(10, 10, 1, 9, '2026-09-19 09:46:40'),
(11, 11, 1, 0, '2026-09-19 08:31:30'),
(12, 12, 1, 8, '2026-09-27 07:16:58'),
(13, 13, 1, 14, '2026-09-27 11:55:24'),
(14, 13, 3, 0, '2026-09-14 17:04:43'),
(15, 14, 1, 8, '2026-09-15 16:28:26'),
(16, 15, 1, 6, '2026-09-27 20:11:52'),
(17, 16, 1, 9, '2026-09-19 08:42:30'),
(18, 17, 1, 8, '2026-09-19 08:42:30'),
(19, 18, 1, 10, '2026-09-10 07:19:27'),
(20, 19, 1, 0, '2026-09-19 08:31:30'),
(21, 20, 1, 10, '2026-09-10 07:19:27'),
(22, 21, 1, 0, '2026-09-15 02:29:51'),
(23, 30, 1, 1, '2026-09-10 07:19:27'),
(24, 44, 3, 1, '2026-09-10 07:19:27'),
(46, 22, 5, 0, '2026-09-19 08:16:35'),
(47, 23, 4, 0, '2026-09-18 08:59:47'),
(74, 3, 4, 9, '2026-09-14 17:17:10'),
(101, 24, 1, 0, '2026-09-19 08:31:30'),
(124, 6, 1, 10, '2026-09-26 18:02:24'),
(127, 2, 1, 10, '2026-09-27 07:16:58');

-- --------------------------------------------------------

--
-- Table structure for table `system_audit_logs`
--

CREATE TABLE `system_audit_logs` (
  `Log_ID` int(11) NOT NULL,
  `User_ID` int(11) NOT NULL,
  `Action` varchar(100) NOT NULL,
  `Entity_ID` int(11) DEFAULT NULL,
  `Description` text DEFAULT NULL,
  `Log_Date` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `system_audit_logs`
--

INSERT INTO `system_audit_logs` (`Log_ID`, `User_ID`, `Action`, `Entity_ID`, `Description`, `Log_Date`) VALUES
(1, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-07 14:53:37'),
(2, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-07 15:00:46'),
(3, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-07 15:01:04'),
(4, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-07 15:02:15'),
(5, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-07 15:03:06'),
(6, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-07 15:04:22'),
(7, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-07 15:21:15'),
(13, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-07 15:24:22'),
(14, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-07 15:25:53'),
(15, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-07 15:34:21'),
(16, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-07 15:37:20'),
(17, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-07 15:48:45'),
(18, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-07 15:54:24'),
(19, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-07 16:08:29'),
(20, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-08 00:51:31'),
(21, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-08 04:04:24'),
(22, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-08 07:25:22'),
(23, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-08 07:26:18'),
(24, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-08 07:26:49'),
(25, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-08 07:28:30'),
(26, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-08 07:32:37'),
(32, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-08 07:48:03'),
(33, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-08 07:51:55'),
(34, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-08 07:52:05'),
(35, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-08 07:56:13'),
(41, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-08 08:03:27'),
(42, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-08 08:07:08'),
(48, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-08 08:10:48'),
(49, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-08 08:58:17'),
(54, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-08 11:25:16'),
(55, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-08 11:57:16'),
(56, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-08 11:57:59'),
(57, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-08 15:35:39'),
(58, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-09 01:32:02'),
(59, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-09 01:32:56'),
(60, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-09 03:12:03'),
(61, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-09 03:38:40'),
(62, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-09 11:12:48'),
(63, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-09 16:38:28'),
(64, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-10 17:52:11'),
(65, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-10 17:53:20'),
(66, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-10 17:54:32'),
(67, 8, 'ONLINE_ORDER_UPDATE', 1, 'Updated order #TRANS-20260911-0001 status to \'Preparing Order\'', '2026-09-10 17:55:52'),
(68, 8, 'ONLINE_ORDER_UPDATE', 3, 'Updated order #TRANS-20260912-0003 status to \'Preparing Order\'', '2026-09-12 03:23:16'),
(69, 8, 'ONLINE_ORDER_UPDATE', 3, 'Updated order #TRANS-20260912-0003 status to \'Preparing to Ship\'', '2026-09-12 03:23:35'),
(70, 8, 'RIDER_ASSIGNED', 3, 'Assigned rider Jhiro Holland to order #TRANS-20260912-0003', '2026-09-12 03:24:00'),
(71, 8, 'ONLINE_ORDER_UPDATE', 3, 'Updated order #TRANS-20260912-0003 status to \'Out for Delivery\'', '2026-09-12 03:24:14'),
(72, 8, 'ONLINE_ORDER_UPDATE', 3, 'Updated order #TRANS-20260912-0003 status to \'Delivered\'', '2026-09-12 03:25:20'),
(73, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-12 03:30:36'),
(74, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-12 03:37:29'),
(75, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-12 03:39:52'),
(76, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-12 03:44:04'),
(77, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-13 16:05:57'),
(78, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-13 16:06:25'),
(79, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-13 17:28:59'),
(80, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 03:28:35'),
(81, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 03:49:34'),
(82, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 06:04:54'),
(83, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 06:15:59'),
(84, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 06:16:24'),
(85, 9, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 06:18:33'),
(86, 9, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 06:19:01'),
(87, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 06:27:15'),
(88, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 06:28:35'),
(89, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 06:48:21'),
(90, 8, 'ONLINE_ORDER_UPDATE', 9, 'Updated order #TRANS-20260914-0009 status to \'Preparing Order\'', '2026-09-14 06:49:30'),
(91, 8, 'ONLINE_ORDER_UPDATE', 9, 'Updated order #TRANS-20260914-0009 status to \'Preparing to Ship\'', '2026-09-14 06:49:54'),
(92, 8, 'RIDER_ASSIGNED', 9, 'Assigned rider Roberto Mondragon to order #TRANS-20260914-0009', '2026-09-14 06:50:09'),
(93, 8, 'ONLINE_ORDER_UPDATE', 9, 'Updated order #TRANS-20260914-0009 status to \'Out for Delivery\'', '2026-09-14 06:50:18'),
(94, 8, 'ONLINE_ORDER_UPDATE', 9, 'Updated order #TRANS-20260914-0009 status to \'Delivered\'', '2026-09-14 06:50:29'),
(95, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 06:51:36'),
(96, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 07:14:34'),
(97, 8, 'ONLINE_ORDER_UPDATE', 12, 'Updated order #TRANS-20260914-0012 status to \'Preparing Order\'', '2026-09-14 07:15:32'),
(98, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 07:21:51'),
(99, 8, 'ONLINE_ORDER_UPDATE', 13, 'Updated order #TRANS-20260914-0013 status to \'Preparing Order\'', '2026-09-14 07:29:20'),
(100, 8, 'ONLINE_ORDER_UPDATE', 13, 'Updated order #TRANS-20260914-0013 status to \'Preparing to Ship\'', '2026-09-14 07:29:30'),
(101, 8, 'ONLINE_ORDER_UPDATE', 14, 'Updated order #TRANS-20260914-0014 status to \'Preparing Order\'', '2026-09-14 07:30:58'),
(102, 8, 'ONLINE_ORDER_UPDATE', 14, 'Updated order #TRANS-20260914-0014 status to \'Preparing to Ship\'', '2026-09-14 07:31:03'),
(103, 8, 'RIDER_ASSIGNED', 14, 'Assigned rider Ronnel Buendia to order #TRANS-20260914-0014', '2026-09-14 07:31:36'),
(104, 8, 'ONLINE_ORDER_UPDATE', 14, 'Updated order #TRANS-20260914-0014 status to \'Out for Delivery\'', '2026-09-14 07:31:43'),
(105, 8, 'RIDER_ASSIGNED', 13, 'Assigned rider Ronnel Buendia to order #TRANS-20260914-0013', '2026-09-14 07:31:58'),
(106, 8, 'ONLINE_ORDER_UPDATE', 13, 'Updated order #TRANS-20260914-0013 status to \'Out for Delivery\'', '2026-09-14 07:32:04'),
(107, 8, 'ONLINE_ORDER_UPDATE', 14, 'Updated order #TRANS-20260914-0014 status to \'Delivered\'', '2026-09-14 07:32:11'),
(108, 8, 'ONLINE_ORDER_UPDATE', 13, 'Updated order #TRANS-20260914-0013 status to \'Delivered\'', '2026-09-14 07:32:15'),
(109, 8, 'ONLINE_ORDER_UPDATE', 15, 'Updated order #TRANS-20260914-0015 status to \'Preparing Order\'', '2026-09-14 07:53:43'),
(110, 8, 'ONLINE_ORDER_UPDATE', 16, 'Updated order #TRANS-20260914-0016 status to \'Preparing Order\'', '2026-09-14 07:56:08'),
(111, 8, 'ONLINE_ORDER_UPDATE', 16, 'Updated order #TRANS-20260914-0016 status to \'Preparing to Ship\'', '2026-09-14 07:56:18'),
(112, 8, 'ONLINE_ORDER_UPDATE', 18, 'Updated order #TRANS-20260914-0018 status to \'Preparing Order\'', '2026-09-14 08:22:27'),
(113, 8, 'ONLINE_ORDER_UPDATE', 18, 'Updated order #TRANS-20260914-0018 status to \'Preparing to Ship\'', '2026-09-14 08:22:42'),
(114, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 08:25:51'),
(115, 8, 'ONLINE_ORDER_UPDATE', 19, 'Updated order #TRANS-20260914-0019 status to \'Preparing Order\'', '2026-09-14 08:27:01'),
(116, 8, 'ONLINE_ORDER_UPDATE', 21, 'Updated order #TRANS-20260914-0021 status to \'Preparing Order\'', '2026-09-14 09:05:00'),
(117, 8, 'ONLINE_ORDER_UPDATE', 20, 'Updated order #TRANS-20260914-0020 status to \'Preparing Order\'', '2026-09-14 09:05:09'),
(118, 8, 'ONLINE_ORDER_UPDATE', 21, 'Updated order #TRANS-20260914-0021 status to \'Preparing to Ship\'', '2026-09-14 09:05:18'),
(119, 8, 'RIDER_ASSIGNED', 21, 'Assigned rider Roberto Mondragon to order #TRANS-20260914-0021', '2026-09-14 09:06:37'),
(120, 8, 'ONLINE_ORDER_UPDATE', 21, 'Updated order #TRANS-20260914-0021 status to \'Out for Delivery\'', '2026-09-14 09:06:49'),
(121, 8, 'ONLINE_ORDER_UPDATE', 21, 'Updated order #TRANS-20260914-0021 status to \'Delivered\'', '2026-09-14 09:06:55'),
(122, 8, 'ONLINE_ORDER_UPDATE', 20, 'Updated order #TRANS-20260914-0020 status to \'Preparing to Ship\'', '2026-09-14 09:07:05'),
(123, 8, 'RIDER_ASSIGNED', 20, 'Assigned rider Roberto Mondragon to order #TRANS-20260914-0020', '2026-09-14 09:07:21'),
(124, 8, 'ONLINE_ORDER_UPDATE', 20, 'Updated order #TRANS-20260914-0020 status to \'Out for Delivery\'', '2026-09-14 09:07:38'),
(125, 8, 'ONLINE_ORDER_UPDATE', 20, 'Updated order #TRANS-20260914-0020 status to \'Delivered\'', '2026-09-14 09:07:43'),
(126, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 12:58:23'),
(127, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 13:20:58'),
(128, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 13:21:24'),
(129, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 13:24:01'),
(130, 8, 'ORDER_CANCELLED', 17, 'Cancelled order #TRANS-20260914-0017', '2026-09-14 13:37:52'),
(131, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 13:55:53'),
(132, 8, 'ONLINE_ORDER_UPDATE', 8, 'Updated order #TRANS-20260914-0008 status to \'Preparing Order\'', '2026-09-14 13:57:06'),
(133, 8, 'ONLINE_ORDER_UPDATE', 8, 'Updated order #TRANS-20260914-0008 status to \'Preparing to Ship\'', '2026-09-14 13:57:12'),
(134, 8, 'RIDER_ASSIGNED', 8, 'Assigned rider Jhon Alejandro to order #TRANS-20260914-0008', '2026-09-14 13:57:48'),
(135, 8, 'ONLINE_ORDER_UPDATE', 8, 'Updated order #TRANS-20260914-0008 status to \'Out for Delivery\'', '2026-09-14 13:58:09'),
(136, 8, 'ONLINE_ORDER_UPDATE', 8, 'Updated order #TRANS-20260914-0008 status to \'Delivered\'', '2026-09-14 13:58:15'),
(137, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 14:14:31'),
(138, 8, 'ORDER_CANCELLED', 11, 'Cancelled order #TRANS-20260914-0011', '2026-09-14 14:20:51'),
(139, 8, 'ORDER_CANCELLED', 10, 'Cancelled order #TRANS-20260914-0010', '2026-09-14 14:21:53'),
(140, 8, 'ONLINE_ORDER_UPDATE', 22, 'Updated order #TRANS-20260914-0022 status to \'Preparing Order\'', '2026-09-14 14:24:20'),
(141, 8, 'ORDER_CANCELLED', 23, 'Cancelled order #TRANS-20260914-0023', '2026-09-14 14:40:18'),
(142, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 14:42:11'),
(143, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 14:44:26'),
(144, 8, 'ONLINE_ORDER_UPDATE', 24, 'Updated order #TRANS-20260914-0024 status to \'Preparing Order\'', '2026-09-14 15:02:04'),
(145, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 16:05:17'),
(146, 8, 'ONLINE_ORDER_UPDATE', 26, 'Updated order #TRANS-20260915-0026 status to \'Preparing Order\'', '2026-09-14 16:16:17'),
(147, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 16:17:32'),
(148, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 17:02:52'),
(149, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 17:03:19'),
(150, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 17:10:45'),
(151, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 17:12:16'),
(152, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 17:25:44'),
(153, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 23:05:05'),
(154, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 23:05:27'),
(155, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-14 23:53:01'),
(156, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 00:19:09'),
(157, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 02:23:22'),
(158, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 02:27:27'),
(159, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 02:33:40'),
(160, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 02:36:00'),
(161, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 02:41:31'),
(162, 8, 'PAYMENT_REJECTED', 36, 'Requested payment proof re-upload for online order #TRANS-20260915-0036', '2026-09-15 02:41:44'),
(163, 8, 'ONLINE_ORDER_UPDATE', 36, 'Updated order #TRANS-20260915-0036 status to \'Preparing Order\'', '2026-09-15 02:47:13'),
(164, 8, 'ONLINE_ORDER_UPDATE', 36, 'Updated order #TRANS-20260915-0036 status to \'Preparing to Ship\'', '2026-09-15 02:47:27'),
(165, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 02:57:21'),
(166, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 03:08:33'),
(167, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 04:07:02'),
(168, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 04:07:33'),
(169, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 05:07:02'),
(170, 8, 'PAYMENT_REJECTED', 37, 'Requested payment proof re-upload for online order #TRANS-20260915-0037', '2026-09-15 05:25:19'),
(171, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 05:34:40'),
(172, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 05:48:55'),
(173, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 06:27:03'),
(174, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 06:29:47'),
(175, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 06:32:46'),
(176, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 07:40:05'),
(177, 8, 'ONLINE_ORDER_UPDATE', 40, 'Updated order #TRANS-20260915-0040 status to \'Preparing Order\'', '2026-09-15 07:43:50'),
(178, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 07:52:05'),
(179, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 08:08:22'),
(180, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 08:12:38'),
(181, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 09:02:41'),
(182, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 09:21:36'),
(183, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 11:05:08'),
(184, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 11:07:22'),
(185, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 12:37:01'),
(186, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 12:52:09'),
(187, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 13:07:50'),
(188, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 13:11:09'),
(189, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 13:31:05'),
(190, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 13:33:50'),
(191, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 13:34:31'),
(192, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 13:37:26'),
(193, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-15 14:21:16'),
(194, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-16 02:02:31'),
(195, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-16 02:03:11'),
(196, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-16 02:03:42'),
(197, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-16 02:04:42'),
(198, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-16 02:06:35'),
(199, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-16 03:20:40'),
(200, 8, 'ONLINE_ORDER_UPDATE', 44, 'Updated order #TRANS-20260916-0044 status to \'Preparing Order\'', '2026-09-16 03:21:45'),
(201, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-16 03:21:58'),
(202, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-16 11:49:19'),
(203, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-16 14:25:08'),
(204, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-17 13:22:31'),
(205, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-18 08:16:14'),
(206, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-18 08:25:25'),
(207, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-18 08:28:38'),
(208, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-18 08:29:23'),
(209, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-18 08:34:39'),
(210, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-18 08:35:50'),
(211, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-18 08:40:05'),
(212, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-18 08:51:01'),
(213, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-18 08:55:12'),
(214, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-18 09:00:02'),
(215, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-18 09:02:37'),
(216, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-18 15:10:38'),
(217, 8, 'ONLINE_ORDER_UPDATE', 41, 'Updated order #TRANS-20260915-0041 status to \'Preparing Order\'', '2026-09-18 15:10:52'),
(218, 8, 'ONLINE_ORDER_UPDATE', 41, 'Updated order #TRANS-20260915-0041 status to \'Preparing to Ship\'', '2026-09-18 15:10:59'),
(219, 8, 'RIDER_ASSIGNED', 41, 'Assigned rider Ronnel Buendia to order #TRANS-20260915-0041', '2026-09-18 15:11:16'),
(220, 8, 'ONLINE_ORDER_UPDATE', 41, 'Updated order #TRANS-20260915-0041 status to \'Out for Delivery\'', '2026-09-18 15:11:36'),
(221, 8, 'ONLINE_ORDER_UPDATE', 41, 'Updated order #TRANS-20260915-0041 status to \'Delivered\'', '2026-09-18 15:11:42'),
(222, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-18 15:11:55'),
(223, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-19 05:40:58'),
(224, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-19 09:19:05'),
(225, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-19 09:21:10'),
(226, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-19 09:23:20'),
(227, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-19 11:26:35'),
(228, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-20 16:08:20'),
(229, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-21 07:52:55'),
(230, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-21 07:53:08'),
(231, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-21 07:53:45'),
(232, 8, 'ONLINE_ORDER_UPDATE', 54, 'Updated order #TRANS-20260919-0054 status to \'Preparing Order\'', '2026-09-21 15:38:40'),
(233, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-21 16:04:02'),
(234, 8, 'ONLINE_ORDER_UPDATE', 52, 'Updated order #TRANS-20260919-0052 status to \'Preparing Order\'', '2026-09-21 16:15:48'),
(235, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-22 06:58:15'),
(236, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-22 11:21:37'),
(237, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-22 13:47:26'),
(238, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-22 14:40:35'),
(239, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-22 14:51:03'),
(240, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-22 15:47:04'),
(241, 5, 'LOGOUT', NULL, 'User logged out.', '2026-09-22 15:47:39'),
(242, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-22 15:47:52'),
(243, 1, 'LOGOUT', NULL, 'User logged out.', '2026-09-22 15:50:11'),
(244, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-22 15:50:17'),
(245, 8, 'LOGOUT', NULL, 'User logged out.', '2026-09-22 15:51:02'),
(246, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-22 15:57:53'),
(247, 1, 'LOGOUT', NULL, 'User logged out.', '2026-09-22 16:15:11'),
(248, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-22 16:15:17'),
(249, 5, 'LOGOUT', NULL, 'User logged out.', '2026-09-22 16:15:47'),
(250, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-22 16:16:10'),
(251, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-22 16:36:03'),
(252, 5, 'LOGOUT', NULL, 'User logged out.', '2026-09-22 16:37:05'),
(253, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-22 16:37:13'),
(254, 1, 'LOGOUT', NULL, 'User logged out.', '2026-09-22 18:09:17'),
(255, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-22 18:09:24'),
(256, 8, 'LOGOUT', NULL, 'User logged out.', '2026-09-22 19:13:52'),
(257, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-22 19:14:11'),
(258, 1, 'LOGOUT', NULL, 'User logged out.', '2026-09-22 19:15:04'),
(259, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-22 19:15:10'),
(260, 8, 'LOGOUT', NULL, 'User logged out.', '2026-09-22 19:46:49'),
(261, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-22 19:47:05'),
(262, 1, 'LOGOUT', NULL, 'User logged out.', '2026-09-23 00:47:46'),
(263, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-23 00:47:54'),
(264, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-23 14:29:34'),
(265, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-23 15:27:56'),
(266, 1, 'LOGOUT', NULL, 'User logged out.', '2026-09-23 15:37:45'),
(267, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-23 15:38:15'),
(268, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-26 02:08:17'),
(269, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-26 02:08:36'),
(270, 5, 'LOGOUT', NULL, 'User logged out.', '2026-09-26 02:10:51'),
(271, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-26 02:10:56'),
(272, 8, 'ONLINE_ORDER_UPDATE', 51, 'Updated order #TRANS-20260919-0051 status to \'Preparing Order\'', '2026-09-26 02:11:52'),
(273, 1, 'LOGOUT', NULL, 'User logged out.', '2026-09-26 05:50:09'),
(274, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-26 06:01:57'),
(275, 1, 'LOGOUT', NULL, 'User logged out.', '2026-09-26 06:38:23'),
(276, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-26 06:38:30'),
(277, 5, 'LOGOUT', NULL, 'User logged out.', '2026-09-26 06:43:26'),
(278, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-26 06:43:33'),
(279, 8, 'ONLINE_ORDER_UPDATE', 53, 'Updated order #TRANS-20260919-0053 status to \'Preparing Order\'', '2026-09-26 07:47:06'),
(280, 8, 'ONLINE_ORDER_UPDATE', 49, 'Updated order #TRANS-20260919-0049 status to \'Preparing Order\'', '2026-09-26 07:48:21'),
(281, 8, 'ONLINE_ORDER_UPDATE', 50, 'Updated order #TRANS-20260919-0050 status to \'Preparing Order\'', '2026-09-26 07:54:56'),
(282, 8, 'ONLINE_ORDER_UPDATE', 46, 'Updated order #TRANS-20260918-0046 status to \'Preparing Order\'', '2026-09-26 08:02:58'),
(283, 8, 'PAYMENT_VERIFIED', 48, 'Approved payment verification for online order #TRANS-20260919-0048', '2026-09-26 08:18:47'),
(284, 8, 'PAYMENT_VERIFIED', 47, 'Approved payment verification for online order #TRANS-20260919-0047', '2026-09-26 08:20:36'),
(285, 8, 'ONLINE_ORDER_UPDATE', 46, 'Updated order #TRANS-20260918-0046 status to \'Preparing to Ship\'', '2026-09-26 08:21:18'),
(286, 8, 'PAYMENT_VERIFIED', 45, 'Approved payment verification for online order #TRANS-20260918-0045', '2026-09-26 08:42:48'),
(287, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-26 09:53:19'),
(288, 8, 'ONLINE_ORDER_UPDATE', 45, 'Updated order #TRANS-20260918-0045 status to \'Preparing Order\'', '2026-09-26 09:55:05'),
(289, 8, 'ONLINE_ORDER_UPDATE', 45, 'Updated order #TRANS-20260918-0045 status to \'Preparing to Ship\'', '2026-09-26 09:55:22'),
(290, 8, 'ONLINE_ORDER_UPDATE', 47, 'Updated order #TRANS-20260919-0047 status to \'Preparing Order\'', '2026-09-26 09:55:30'),
(291, 8, 'PAYMENT_VERIFIED', 43, 'Approved payment verification for online order #TRANS-20260916-0043', '2026-09-26 09:56:54'),
(292, 8, 'ONLINE_ORDER_UPDATE', 43, 'Updated order #TRANS-20260916-0043 status to \'Preparing to Ship\'', '2026-09-26 10:03:14'),
(293, 8, 'ONLINE_ORDER_UPDATE', 48, 'Updated order #TRANS-20260919-0048 status to \'Preparing to Ship\'', '2026-09-26 10:04:23'),
(294, 8, 'PAYMENT_VERIFIED', 29, 'Approved payment verification for online order #TRANS-20260915-0029', '2026-09-26 10:04:44'),
(295, 8, 'ONLINE_ORDER_UPDATE', 29, 'Updated order #TRANS-20260915-0029 status to \'Preparing to Ship\'', '2026-09-26 10:04:56'),
(296, 8, 'LOGOUT', NULL, 'User logged out.', '2026-09-26 10:11:38'),
(297, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-26 10:11:45'),
(298, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-26 10:28:44'),
(299, 1, 'LOGOUT', NULL, 'User logged out.', '2026-09-26 10:28:53'),
(300, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-26 10:29:24'),
(301, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-26 17:48:54'),
(302, 5, 'LOGOUT', NULL, 'User logged out.', '2026-09-26 17:57:56'),
(303, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-26 17:58:15'),
(304, 1, 'LOGOUT', NULL, 'User logged out.', '2026-09-26 18:01:13'),
(305, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-26 18:01:19'),
(306, 5, 'LOGOUT', NULL, 'User logged out.', '2026-09-26 18:08:39'),
(307, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-26 18:08:50'),
(308, 8, 'LOGOUT', NULL, 'User logged out.', '2026-09-27 01:31:11'),
(309, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 01:31:18'),
(310, 5, 'LOGOUT', NULL, 'User logged out.', '2026-09-27 01:33:31'),
(311, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 01:33:47'),
(312, 1, 'LOGOUT', NULL, 'User logged out.', '2026-09-27 01:34:04'),
(313, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 01:34:13'),
(314, 5, 'LOGOUT', NULL, 'User logged out.', '2026-09-27 01:40:01'),
(315, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 01:40:09'),
(316, 8, 'LOGOUT', NULL, 'User logged out.', '2026-09-27 01:40:30'),
(317, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 01:40:48'),
(318, 1, 'LOGOUT', NULL, 'User logged out.', '2026-09-27 01:53:22'),
(319, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 01:53:30'),
(320, 5, 'LOGOUT', NULL, 'User logged out.', '2026-09-27 01:54:15'),
(321, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 01:54:45'),
(322, 1, 'LOGOUT', NULL, 'User logged out.', '2026-09-27 02:11:03'),
(323, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 02:11:15'),
(324, 8, 'LOGOUT', NULL, 'User logged out.', '2026-09-27 02:12:01'),
(325, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 02:12:12'),
(326, 5, 'LOGOUT', NULL, 'User logged out.', '2026-09-27 02:12:52'),
(327, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 02:13:01'),
(328, 8, 'LOGOUT', NULL, 'User logged out.', '2026-09-27 02:31:48'),
(329, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 02:32:01'),
(330, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 03:46:25'),
(331, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 04:35:56'),
(332, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 11:02:28'),
(333, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 11:02:38'),
(334, 5, 'LOGOUT', NULL, 'User logged out.', '2026-09-27 11:02:49'),
(335, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 11:02:54'),
(336, 8, 'LOGOUT', NULL, 'User logged out.', '2026-09-27 11:03:15'),
(337, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 11:03:21'),
(338, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 11:08:05'),
(339, 5, 'LOGOUT', NULL, 'User logged out.', '2026-09-27 11:09:01'),
(340, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 11:09:06'),
(341, 8, 'PAYMENT_VERIFIED', 39, 'Approved payment verification for online order #TRANS-20260915-0039', '2026-09-27 11:31:07'),
(342, 8, 'RIDER_ASSIGNED', 29, 'Assigned rider Augustus Bartolome to order #TRANS-20260915-0029', '2026-09-27 11:41:31'),
(343, 8, 'RIDER_ASSIGNED', 47, 'Assigned rider Rome Bartolome to order #TRANS-20260919-0047', '2026-09-27 11:51:12'),
(344, 8, 'ONLINE_ORDER_UPDATE', 39, 'Updated order #TRANS-20260915-0039 status to \'Preparing to Ship\'', '2026-09-27 12:07:03'),
(345, 8, 'ONLINE_ORDER_UPDATE', 29, 'Updated order #TRANS-20260915-0029 status to \'Out for Delivery\'', '2026-09-27 12:10:22'),
(346, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 12:46:16'),
(347, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 18:02:20'),
(348, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 18:02:49'),
(349, 1, 'LOGOUT', NULL, 'User logged out.', '2026-09-27 18:03:12'),
(350, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 18:03:18'),
(351, 5, 'LOGOUT', NULL, 'User logged out.', '2026-09-27 18:03:42'),
(352, 1, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 18:03:52'),
(353, 8, 'PAYMENT_VERIFIED', 27, 'Approved payment verification for online order #TRANS-20260915-0027', '2026-09-27 18:10:55'),
(354, 8, 'LOGOUT', NULL, 'User logged out.', '2026-09-27 20:18:29'),
(355, 5, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 20:18:33'),
(356, 5, 'LOGOUT', NULL, 'User logged out.', '2026-09-27 20:25:41'),
(357, 8, 'LOGIN', NULL, 'User logged in successfully.', '2026-09-27 20:25:52');

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `User_ID` int(11) NOT NULL,
  `Username` varchar(50) NOT NULL,
  `First_Name` varchar(100) NOT NULL,
  `Last_Name` varchar(100) NOT NULL,
  `Email` varchar(255) DEFAULT NULL,
  `Password_Hash` varchar(255) NOT NULL,
  `Role` enum('ADMIN','INVENTORY_STAFF','CASHIER','OWNER') NOT NULL,
  `Status` enum('ACTIVE','INACTIVE') DEFAULT 'ACTIVE',
  `Last_Login` datetime DEFAULT NULL,
  `Changed_Password` tinyint(1) DEFAULT 0,
  `Login_Attempts` tinyint(4) DEFAULT 3,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp(),
  `Reset_Code` varchar(10) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`User_ID`, `Username`, `First_Name`, `Last_Name`, `Email`, `Password_Hash`, `Role`, `Status`, `Last_Login`, `Changed_Password`, `Login_Attempts`, `Created_At`, `Reset_Code`) VALUES
(1, 'admin', 'Miguel', 'Olinares', 'shoyoumatiga@gmail.com', '$2y$10$/e1SSIUg4JaxeOHxbw7Y1OSz0JDdUU7rVrO0VR/B8RjHLFb3BKpyi', 'ADMIN', 'ACTIVE', '2026-09-28 02:03:52', 0, 3, '2026-01-27 11:50:17', NULL),
(5, 'staff1', 'John', 'Doe', '10cineeeee@gmail.com', '$2y$10$AVlKenX3TpcB.MqLVPjCROKI.rgPuLb2TI/tbPMK7fJNZAAcZnI/6', 'INVENTORY_STAFF', 'ACTIVE', '2026-09-28 04:18:33', 0, 3, '2026-02-10 15:13:14', '0'),
(6, 'France', 'Francine', 'Obis', 'loa.bsitoutreach.s0015@gmail.com', '$2y$10$GoiErggN2PYVw1tmdycRDuKIlT9BymjWifmQyt1UdaTnlCO3jrDNO', 'INVENTORY_STAFF', 'ACTIVE', '2026-03-18 01:04:32', 0, 3, '2026-03-17 16:59:16', '0'),
(8, 'cashier', 'Liza', 'Soberano', 'xxx.nishimura@gmail.com', '$2y$10$ThCadxcPAiJEe.KIJbBfceZpmo.Bu11VGJdFUS3iv1DbkrlFgvDy6', 'CASHIER', 'ACTIVE', '2026-09-28 04:25:52', 0, 3, '2026-03-26 00:51:44', '739742'),
(9, 'Samantha', 'Samantha', 'Oriano', '10franceeeee@gmail.com', '$2y$10$XZPrQeZL/UJhdBhQ9MtcUOswaPVAcOtM6sUXA4686SvLifcAL.2kC', 'INVENTORY_STAFF', 'ACTIVE', '2026-09-14 14:19:01', 0, 3, '2026-09-14 06:17:44', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `variant_images`
--

CREATE TABLE `variant_images` (
  `Image_ID` int(11) NOT NULL,
  `Variant_ID` int(11) NOT NULL,
  `Image_Path` varchar(500) NOT NULL,
  `Sort_Order` int(11) DEFAULT 0,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `activity`
--
ALTER TABLE `activity`
  ADD PRIMARY KEY (`Activity_ID`),
  ADD UNIQUE KEY `Transaction_Number` (`Activity_Number`),
  ADD KEY `Processed_By` (`Processed_By`),
  ADD KEY `Approved_By` (`Approved_By`),
  ADD KEY `Customer_ID` (`Customer_ID`),
  ADD KEY `Supplier_ID` (`Supplier_ID`);

--
-- Indexes for table `activity_details`
--
ALTER TABLE `activity_details`
  ADD PRIMARY KEY (`Detail_ID`),
  ADD KEY `Transaction_ID` (`Activity_ID`),
  ADD KEY `Variant_ID` (`Variant_ID`);

--
-- Indexes for table `audit_details`
--
ALTER TABLE `audit_details`
  ADD PRIMARY KEY (`Detail_ID`),
  ADD KEY `Audit_ID` (`Audit_ID`),
  ADD KEY `Variant_ID` (`Variant_ID`);

--
-- Indexes for table `cart_action_logs`
--
ALTER TABLE `cart_action_logs`
  ADD PRIMARY KEY (`log_id`);

--
-- Indexes for table `category`
--
ALTER TABLE `category`
  ADD PRIMARY KEY (`Category_ID`),
  ADD UNIQUE KEY `Category_Name` (`Category_Name`);

--
-- Indexes for table `chat_messages`
--
ALTER TABLE `chat_messages`
  ADD PRIMARY KEY (`Message_ID`),
  ADD KEY `idx_customer` (`Customer_ID`),
  ADD KEY `idx_order` (`Order_ID`),
  ADD KEY `idx_sender` (`Sender_ID`),
  ADD KEY `idx_unread` (`Is_Read`);

--
-- Indexes for table `colors`
--
ALTER TABLE `colors`
  ADD PRIMARY KEY (`Color_ID`),
  ADD UNIQUE KEY `Color_Name` (`Color_Name`);

--
-- Indexes for table `customer`
--
ALTER TABLE `customer`
  ADD PRIMARY KEY (`Customer_ID`),
  ADD UNIQUE KEY `Username` (`Username`),
  ADD UNIQUE KEY `Email` (`Email`);

--
-- Indexes for table `customer_addresses`
--
ALTER TABLE `customer_addresses`
  ADD PRIMARY KEY (`Address_ID`),
  ADD KEY `Customer_ID` (`Customer_ID`);

--
-- Indexes for table `customer_cart`
--
ALTER TABLE `customer_cart`
  ADD PRIMARY KEY (`Cart_ID`),
  ADD KEY `Customer_ID` (`Customer_ID`);

--
-- Indexes for table `customer_orders`
--
ALTER TABLE `customer_orders`
  ADD PRIMARY KEY (`Order_ID`),
  ADD KEY `Customer_ID` (`Customer_ID`);

--
-- Indexes for table `customer_order_items`
--
ALTER TABLE `customer_order_items`
  ADD PRIMARY KEY (`Item_ID`),
  ADD KEY `Order_ID` (`Order_ID`);

--
-- Indexes for table `daily_audits`
--
ALTER TABLE `daily_audits`
  ADD PRIMARY KEY (`Audit_ID`),
  ADD UNIQUE KEY `unique_audit` (`Audit_Date`,`Audit_Type`),
  ADD KEY `Initiated_By` (`Initiated_By`),
  ADD KEY `Approved_By` (`Approved_By`);

--
-- Indexes for table `inventory`
--
ALTER TABLE `inventory`
  ADD PRIMARY KEY (`Inventory_ID`),
  ADD UNIQUE KEY `Variant_ID` (`Variant_ID`);

--
-- Indexes for table `notifications`
--
ALTER TABLE `notifications`
  ADD PRIMARY KEY (`Notification_ID`);

--
-- Indexes for table `pos_cart_sessions`
--
ALTER TABLE `pos_cart_sessions`
  ADD PRIMARY KEY (`user_id`);

--
-- Indexes for table `products`
--
ALTER TABLE `products`
  ADD PRIMARY KEY (`Product_ID`),
  ADD UNIQUE KEY `Code_Name` (`Code_Name`),
  ADD KEY `Category_ID` (`Category_ID`);

--
-- Indexes for table `product_reviews`
--
ALTER TABLE `product_reviews`
  ADD PRIMARY KEY (`Review_ID`),
  ADD UNIQUE KEY `Item_ID` (`Item_ID`),
  ADD KEY `Sale_ID` (`Sale_ID`),
  ADD KEY `Variant_ID` (`Variant_ID`),
  ADD KEY `Product_ID` (`Product_ID`),
  ADD KEY `Customer_ID` (`Customer_ID`);

--
-- Indexes for table `product_variants`
--
ALTER TABLE `product_variants`
  ADD PRIMARY KEY (`Variant_ID`),
  ADD UNIQUE KEY `SKU` (`SKU`),
  ADD UNIQUE KEY `unique_variant` (`Product_ID`,`Size_ID`,`Color_ID`),
  ADD UNIQUE KEY `Barcode` (`Barcode`),
  ADD KEY `Size_ID` (`Size_ID`),
  ADD KEY `Color_ID` (`Color_ID`);

--
-- Indexes for table `promotions`
--
ALTER TABLE `promotions`
  ADD PRIMARY KEY (`Promo_ID`);

--
-- Indexes for table `promotion_products`
--
ALTER TABLE `promotion_products`
  ADD PRIMARY KEY (`Promo_ID`,`Variant_ID`),
  ADD KEY `Product_ID` (`Variant_ID`);

--
-- Indexes for table `purchase_orders`
--
ALTER TABLE `purchase_orders`
  ADD PRIMARY KEY (`Purchase_Order_ID`),
  ADD KEY `Supplier_ID` (`Supplier_ID`),
  ADD KEY `User_ID` (`User_ID`);

--
-- Indexes for table `rtv_records`
--
ALTER TABLE `rtv_records`
  ADD PRIMARY KEY (`rtv_id`),
  ADD KEY `Variant_ID` (`Variant_ID`),
  ADD KEY `Supplier_ID` (`Supplier_ID`),
  ADD KEY `fk_rtv_sales` (`Sale_ID`);

--
-- Indexes for table `sales`
--
ALTER TABLE `sales`
  ADD PRIMARY KEY (`Sale_ID`),
  ADD UNIQUE KEY `Sale_Number` (`Transaction_Number`),
  ADD KEY `Customer_ID` (`Customer_ID`),
  ADD KEY `User_ID` (`User_ID`);

--
-- Indexes for table `sales_item`
--
ALTER TABLE `sales_item`
  ADD PRIMARY KEY (`Item_ID`),
  ADD KEY `Sale_ID` (`Sale_ID`),
  ADD KEY `Variant_ID` (`Variant_ID`);

--
-- Indexes for table `settings`
--
ALTER TABLE `settings`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `sizes`
--
ALTER TABLE `sizes`
  ADD PRIMARY KEY (`Size_ID`),
  ADD UNIQUE KEY `unique_size_unit` (`Size`,`Size_Unit`);

--
-- Indexes for table `stock_audit_details`
--
ALTER TABLE `stock_audit_details`
  ADD PRIMARY KEY (`audit_detail_id`);

--
-- Indexes for table `store_otp`
--
ALTER TABLE `store_otp`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_email_purpose` (`email`,`purpose`),
  ADD KEY `idx_created` (`created_at`);

--
-- Indexes for table `store_reviews`
--
ALTER TABLE `store_reviews`
  ADD PRIMARY KEY (`Review_ID`);

--
-- Indexes for table `supplier`
--
ALTER TABLE `supplier`
  ADD PRIMARY KEY (`Supplier_ID`);

--
-- Indexes for table `supplier_inventory`
--
ALTER TABLE `supplier_inventory`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_var_sup` (`Variant_ID`,`Supplier_ID`),
  ADD KEY `idx_variant` (`Variant_ID`),
  ADD KEY `idx_supplier` (`Supplier_ID`);

--
-- Indexes for table `system_audit_logs`
--
ALTER TABLE `system_audit_logs`
  ADD PRIMARY KEY (`Log_ID`),
  ADD KEY `User_ID` (`User_ID`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`User_ID`),
  ADD UNIQUE KEY `Username` (`Username`),
  ADD UNIQUE KEY `idx_user_email` (`Email`);

--
-- Indexes for table `variant_images`
--
ALTER TABLE `variant_images`
  ADD PRIMARY KEY (`Image_ID`),
  ADD KEY `Variant_ID` (`Variant_ID`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `activity`
--
ALTER TABLE `activity`
  MODIFY `Activity_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=161;

--
-- AUTO_INCREMENT for table `activity_details`
--
ALTER TABLE `activity_details`
  MODIFY `Detail_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=174;

--
-- AUTO_INCREMENT for table `audit_details`
--
ALTER TABLE `audit_details`
  MODIFY `Detail_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=469;

--
-- AUTO_INCREMENT for table `cart_action_logs`
--
ALTER TABLE `cart_action_logs`
  MODIFY `log_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=13;

--
-- AUTO_INCREMENT for table `category`
--
ALTER TABLE `category`
  MODIFY `Category_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- AUTO_INCREMENT for table `chat_messages`
--
ALTER TABLE `chat_messages`
  MODIFY `Message_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=106;

--
-- AUTO_INCREMENT for table `colors`
--
ALTER TABLE `colors`
  MODIFY `Color_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=21;

--
-- AUTO_INCREMENT for table `customer`
--
ALTER TABLE `customer`
  MODIFY `Customer_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=59;

--
-- AUTO_INCREMENT for table `customer_addresses`
--
ALTER TABLE `customer_addresses`
  MODIFY `Address_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=53;

--
-- AUTO_INCREMENT for table `customer_cart`
--
ALTER TABLE `customer_cart`
  MODIFY `Cart_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=934;

--
-- AUTO_INCREMENT for table `customer_orders`
--
ALTER TABLE `customer_orders`
  MODIFY `Order_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=51;

--
-- AUTO_INCREMENT for table `customer_order_items`
--
ALTER TABLE `customer_order_items`
  MODIFY `Item_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=68;

--
-- AUTO_INCREMENT for table `daily_audits`
--
ALTER TABLE `daily_audits`
  MODIFY `Audit_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=34;

--
-- AUTO_INCREMENT for table `inventory`
--
ALTER TABLE `inventory`
  MODIFY `Inventory_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=39;

--
-- AUTO_INCREMENT for table `notifications`
--
ALTER TABLE `notifications`
  MODIFY `Notification_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=522;

--
-- AUTO_INCREMENT for table `products`
--
ALTER TABLE `products`
  MODIFY `Product_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=21;

--
-- AUTO_INCREMENT for table `product_reviews`
--
ALTER TABLE `product_reviews`
  MODIFY `Review_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `product_variants`
--
ALTER TABLE `product_variants`
  MODIFY `Variant_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=25;

--
-- AUTO_INCREMENT for table `promotions`
--
ALTER TABLE `promotions`
  MODIFY `Promo_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=13;

--
-- AUTO_INCREMENT for table `purchase_orders`
--
ALTER TABLE `purchase_orders`
  MODIFY `Purchase_Order_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=9;

--
-- AUTO_INCREMENT for table `rtv_records`
--
ALTER TABLE `rtv_records`
  MODIFY `rtv_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=10;

--
-- AUTO_INCREMENT for table `sales`
--
ALTER TABLE `sales`
  MODIFY `Sale_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=65;

--
-- AUTO_INCREMENT for table `sales_item`
--
ALTER TABLE `sales_item`
  MODIFY `Item_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=90;

--
-- AUTO_INCREMENT for table `settings`
--
ALTER TABLE `settings`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `sizes`
--
ALTER TABLE `sizes`
  MODIFY `Size_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- AUTO_INCREMENT for table `stock_audit_details`
--
ALTER TABLE `stock_audit_details`
  MODIFY `audit_detail_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `store_otp`
--
ALTER TABLE `store_otp`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=20;

--
-- AUTO_INCREMENT for table `store_reviews`
--
ALTER TABLE `store_reviews`
  MODIFY `Review_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `supplier`
--
ALTER TABLE `supplier`
  MODIFY `Supplier_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `supplier_inventory`
--
ALTER TABLE `supplier_inventory`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=145;

--
-- AUTO_INCREMENT for table `system_audit_logs`
--
ALTER TABLE `system_audit_logs`
  MODIFY `Log_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=358;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `User_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=10;

--
-- AUTO_INCREMENT for table `variant_images`
--
ALTER TABLE `variant_images`
  MODIFY `Image_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `activity`
--
ALTER TABLE `activity`
  ADD CONSTRAINT `activity_ibfk_1` FOREIGN KEY (`Processed_By`) REFERENCES `users` (`User_ID`),
  ADD CONSTRAINT `activity_ibfk_2` FOREIGN KEY (`Approved_By`) REFERENCES `users` (`User_ID`),
  ADD CONSTRAINT `activity_ibfk_3` FOREIGN KEY (`Customer_ID`) REFERENCES `customer` (`Customer_ID`),
  ADD CONSTRAINT `activity_ibfk_4` FOREIGN KEY (`Supplier_ID`) REFERENCES `supplier` (`Supplier_ID`);

--
-- Constraints for table `audit_details`
--
ALTER TABLE `audit_details`
  ADD CONSTRAINT `audit_details_ibfk_1` FOREIGN KEY (`Audit_ID`) REFERENCES `daily_audits` (`Audit_ID`) ON DELETE CASCADE,
  ADD CONSTRAINT `audit_details_ibfk_2` FOREIGN KEY (`Variant_ID`) REFERENCES `product_variants` (`Variant_ID`);

--
-- Constraints for table `customer_addresses`
--
ALTER TABLE `customer_addresses`
  ADD CONSTRAINT `fk_customer_addresses_customer` FOREIGN KEY (`Customer_ID`) REFERENCES `customer` (`Customer_ID`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
