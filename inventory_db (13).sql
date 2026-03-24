-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Mar 22, 2026 at 04:41 PM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `inventory_db`
--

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
(1, 1, 'REMOVE_ITEM', 'Removed \"Nike Nike Air Force 1 Low\" from cart', '2026-03-22 04:14:28'),
(2, 1, 'REMOVE_ITEM', 'Removed \"Nike Nike Benassi Slides\" from cart', '2026-03-22 04:14:35'),
(3, 1, 'REMOVE_ITEM', 'Removed \"Nike Nike Benassi Slides\" from cart', '2026-03-22 04:15:12'),
(4, 1, 'REMOVE_ITEM', 'Removed \"Nike Nike Air Force 1 Low\" from cart', '2026-03-22 04:15:21'),
(5, 1, 'REDUCE_QTY', 'Reduced \"Nike Nike Air Force 1 Low\" to 1', '2026-03-22 04:15:35'),
(6, 1, 'REMOVE_ITEM', 'Removed \"Nike Nike Benassi Slides\" from cart', '2026-03-22 04:15:51'),
(7, 1, 'CLEAR_CART', 'Cleared 1 items', '2026-03-22 04:16:22'),
(8, 1, 'REMOVE_ITEM', 'Removed \"Nike Nike Benassi Slides\" from cart', '2026-03-22 04:19:45'),
(9, 1, 'REMOVE_ITEM', 'Removed \"Nike Nike Benassi Slides\" from cart', '2026-03-22 04:21:37'),
(10, 1, 'CLEAR_CART', 'Cleared 1 items', '2026-03-22 04:21:52');

-- --------------------------------------------------------

--
-- Table structure for table `cash_drawer`
--

CREATE TABLE `cash_drawer` (
  `Drawer_ID` int(11) NOT NULL,
  `User_ID` int(11) NOT NULL,
  `Opening_Balance` decimal(12,2) NOT NULL,
  `Expected_Closing_Balance` decimal(12,2) DEFAULT NULL,
  `Actual_Closing_Balance` decimal(12,2) DEFAULT NULL,
  `Discrepancy` decimal(12,2) DEFAULT NULL,
  `Opened_At` timestamp NOT NULL DEFAULT current_timestamp(),
  `Closed_At` timestamp NULL DEFAULT NULL,
  `Status` enum('OPEN','CLOSED') DEFAULT 'OPEN'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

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
(5, 'Socks');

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
(2, 'Black'),
(5, 'Blue'),
(3, 'Grey'),
(4, 'Red'),
(1, 'White');

-- --------------------------------------------------------

--
-- Table structure for table `customer`
--

CREATE TABLE `customer` (
  `Customer_ID` int(11) NOT NULL,
  `FB_Name` varchar(50) NOT NULL,
  `Contact_Number` varchar(15) DEFAULT NULL,
  `FB_Link` varchar(100) DEFAULT NULL,
  `Delivery_Address` varchar(100) DEFAULT NULL,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `customer`
--

INSERT INTO `customer` (`Customer_ID`, `FB_Name`, `Contact_Number`, `FB_Link`, `Delivery_Address`, `Created_At`) VALUES
(1, 'Andres', '123590901', 'https://www.facebook.com/', 'Las Pinas City', '2026-02-01 16:34:36');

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
(5, 1, 12, '2026-03-22 14:07:21'),
(6, 2, 8, '2026-03-22 06:15:08'),
(7, 3, 17, '2026-03-22 15:39:00'),
(8, 4, 6, '2026-03-22 15:39:00'),
(9, 5, 9, '2026-03-22 15:39:00');

-- --------------------------------------------------------

--
-- Table structure for table `pos_cart_sessions`
--

CREATE TABLE `pos_cart_sessions` (
  `user_id` int(11) NOT NULL,
  `cart_data` longtext DEFAULT NULL,
  `discount_percentage` decimal(5,2) DEFAULT 0.00,
  `discount_fixed` decimal(10,2) DEFAULT 0.00,
  `order_type` varchar(20) DEFAULT 'walk-in',
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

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
  `Updated_At` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `products`
--

INSERT INTO `products` (`Product_ID`, `Brand`, `Category_ID`, `Product_Name`, `Code_Name`, `Cost_Price`, `Selling_Price`, `Image_Path`, `Status`, `Date_Added`, `Updated_At`) VALUES
(1, 'Nike', 1, 'Nike Air Force 1 Low', 'NK-AF1-L', 4200.00, 5500.00, 'https://lzd-img-global.slatic.net/g/p/48a94c3cc3585ac2a22f6cff431802e4.jpg_720x720q80.jpg_.webp', 'ACTIVE', '2026-02-01 08:29:54', '2026-03-17 10:03:26'),
(2, 'Adidas', 1, 'Adidas Ultraboost 22', 'AD-UB22', 6000.00, 7800.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(3, 'Puma', 1, 'Puma RS-X Reinvention', 'PM-RSX', 4800.00, 6200.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(4, 'Nike', 2, 'Nike Benassi Slides', 'NK-BEN', 1200.00, 1800.00, 'https://i.pinimg.com/originals/b3/fb/f9/b3fbf9540f88f49951e97ad743e518a0.jpg', 'ACTIVE', '2026-02-01 08:29:54', '2026-03-17 10:06:17'),
(5, 'Adidas', 2, 'Adidas Adilette Comfort', 'AD-ADI', 1300.00, 1900.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(6, 'Puma', 2, 'Puma Popcat Slides', 'PM-POP', 1100.00, 1700.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(7, 'Nike', 3, 'Nike Brasilia Training Bag', 'NK-BRS', 2200.00, 3200.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(8, 'Adidas', 3, 'Adidas Classic Backpack', 'AD-BACK', 2400.00, 3500.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(9, 'Puma', 3, 'Puma Phase Backpack', 'PM-PHASE', 2000.00, 3000.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(10, 'Nike', 4, 'Nike Dri-FIT Basketball Jersey', 'NK-JRSY', 1500.00, 2300.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(11, 'Adidas', 4, 'Adidas Football Jersey', 'AD-JRSY', 1600.00, 2500.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(12, 'Puma', 4, 'Puma Training Jersey', 'PM-JRSY', 1400.00, 2200.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(13, 'Nike', 5, 'Nike Everyday Crew Socks', 'NK-SOCK', 500.00, 900.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(14, 'Adidas', 5, 'Adidas Cushioned Crew Socks', 'AD-SOCK', 550.00, 950.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(15, 'Puma', 5, 'Puma Sports Socks', 'PM-SOCK', 480.00, 850.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54');

-- --------------------------------------------------------

--
-- Table structure for table `product_variants`
--

CREATE TABLE `product_variants` (
  `Variant_ID` int(11) NOT NULL,
  `Product_ID` int(11) NOT NULL,
  `Size_ID` int(11) NOT NULL,
  `Color_ID` int(11) NOT NULL,
  `SKU` varchar(50) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `product_variants`
--

INSERT INTO `product_variants` (`Variant_ID`, `Product_ID`, `Size_ID`, `Color_ID`, `SKU`) VALUES
(1, 1, 3, 1, 'SHOES-WHITE-9'),
(2, 1, 4, 1, 'SHOES-WHT-10'),
(3, 1, 3, 2, 'SHOES-BLK-9'),
(4, 1, 4, 2, 'SHOES-BLK-10'),
(5, 4, 2, 1, 'SLIDES-WHT-8');

-- --------------------------------------------------------

--
-- Table structure for table `promotions`
--

CREATE TABLE `promotions` (
  `Promo_ID` int(11) NOT NULL,
  `Promo_Name` varchar(100) NOT NULL,
  `Discount_Type` enum('PERCENTAGE','FIXED','B1T1') NOT NULL,
  `Discount_Value` decimal(10,2) DEFAULT 0.00,
  `Start_Date` date NOT NULL,
  `End_Date` date NOT NULL,
  `Is_Active` tinyint(1) DEFAULT 1,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `promotion_products`
--

CREATE TABLE `promotion_products` (
  `Promo_ID` int(11) NOT NULL,
  `Product_ID` int(11) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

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
  `Notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `purchase_orders`
--

INSERT INTO `purchase_orders` (`Purchase_Order_ID`, `PO_Number`, `Variant_ID`, `Quantity_Ordered`, `Quantity_Received`, `Supplier_ID`, `User_ID`, `Cost_Price`, `Total_Cost`, `Order_Date`, `Expected_Date`, `Received_Date`, `Status`, `Notes`) VALUES
(1, 'PO-20260209-2841', 5, 2, 2, 1, 1, 1200.00, 2400.00, '2026-02-09 14:57:46', '2026-03-10', '2026-02-09', 'RECEIVED', ''),
(2, 'PO-20260209-6497', 2, 10, 10, 1, 1, 4200.00, 42000.00, '2026-02-09 15:01:38', '0000-00-00', '2026-02-10', 'RECEIVED', ''),
(3, 'PO-20260210-7213', 2, 10, 0, 1, 5, 4200.00, 42000.00, '2026-02-10 15:28:30', '2026-02-25', NULL, 'PENDING', ''),
(4, 'PO-20260210-3320', 5, 5, 0, 1, 1, 1200.00, 6000.00, '2026-02-10 15:33:29', '2026-02-20', NULL, 'PENDING', '');

-- --------------------------------------------------------

--
-- Table structure for table `rtv_records`
--

CREATE TABLE `rtv_records` (
  `rtv_id` int(11) NOT NULL,
  `Variant_ID` int(11) NOT NULL,
  `Supplier_ID` int(11) NOT NULL,
  `Quantity` int(11) NOT NULL,
  `Reason` text DEFAULT NULL,
  `Processor` varchar(255) DEFAULT NULL,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `sales`
--

CREATE TABLE `sales` (
  `Sale_ID` int(11) NOT NULL,
  `Sale_Number` varchar(50) NOT NULL,
  `Customer_ID` int(11) DEFAULT NULL,
  `User_ID` int(11) NOT NULL,
  `Total_Amount` decimal(12,2) NOT NULL,
  `Amount_Paid` decimal(12,2) NOT NULL,
  `Change_Amount` decimal(10,2) GENERATED ALWAYS AS (`Amount_Paid` - `Total_Amount`) STORED,
  `is_Online` enum('Yes','No') NOT NULL DEFAULT 'No',
  `Payment_Method` enum('CASH','GCASH','BANK_TRANSFER','COD','CREDIT_CARD') NOT NULL,
  `Reference_Number` varchar(50) DEFAULT NULL,
  `Drawer_ID` int(11) DEFAULT NULL,
  `Sale_Date` timestamp NOT NULL DEFAULT current_timestamp(),
  `Status` enum('COMPLETED','PENDING','CANCELLED','REFUNDED','VOIDED') DEFAULT 'COMPLETED',
  `Discount` decimal(10,2) DEFAULT 0.00,
  `Discount_Type` enum('PERCENT','FIXED') DEFAULT 'FIXED',
  `Discount_Amount` decimal(10,2) DEFAULT 0.00,
  `Promo_Discount` decimal(10,2) DEFAULT 0.00,
  `Net_Amount` decimal(10,2) DEFAULT 0.00
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `sales`
--

INSERT INTO `sales` (`Sale_ID`, `Sale_Number`, `Customer_ID`, `User_ID`, `Total_Amount`, `Amount_Paid`, `is_Online`, `Payment_Method`, `Reference_Number`, `Drawer_ID`, `Sale_Date`, `Status`, `Discount`, `Discount_Type`, `Discount_Amount`, `Promo_Discount`, `Net_Amount`) VALUES
(10, 'SALE-20260201-6120', NULL, 1, 5500.00, 10000.00, 'No', 'CASH', '', NULL, '2026-02-01 15:50:26', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 5500.00),
(11, 'SALE-20260201-1404', NULL, 1, 11000.00, 100000.00, 'No', 'CASH', '', NULL, '2026-02-01 15:51:56', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(12, 'SALE-20260201-5958', NULL, 1, 1800.00, 1800.00, 'No', 'CASH', '', NULL, '2026-02-01 16:10:23', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(13, 'SALE-20260201-6979', 1, 1, 5500.00, 10000.00, 'Yes', 'COD', '', NULL, '2026-02-01 16:34:36', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(14, 'SALE-20260210-3203', NULL, 1, 1800.00, 2000.00, 'No', 'CASH', '', NULL, '2026-02-10 13:42:16', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(15, 'SALE-20260210-7663', NULL, 1, 1800.00, 10000.00, 'No', 'CASH', '', NULL, '2026-02-10 13:58:12', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(16, 'SALE-20260210-5253', NULL, 1, 1800.00, 10000.00, 'No', 'CASH', '', NULL, '2026-02-10 14:04:30', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(17, 'SALE-20260210-9812', NULL, 1, 5500.00, 5500.00, 'No', 'GCASH', '12390909090', NULL, '2026-02-10 14:04:58', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(18, 'SALE-20260210-3787', NULL, 1, 5500.00, 5500.00, 'No', 'GCASH', '12390909090', NULL, '2026-02-10 14:11:38', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(19, 'SALE-20260210-4869', NULL, 1, 5500.00, 6000.00, 'No', 'CASH', '', NULL, '2026-02-10 14:12:02', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(20, 'SALE-20260210-9943', NULL, 1, 5500.00, 50000.00, 'No', 'CASH', '', NULL, '2026-02-10 14:18:30', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(21, 'SALE-20260210-5118', NULL, 1, 5500.00, 50000.00, 'No', 'CASH', '', NULL, '2026-02-10 14:23:34', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(22, 'SALE-20260210-4870', NULL, 1, 5500.00, 6000.00, 'No', 'CASH', '', NULL, '2026-02-10 14:24:16', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(23, 'SALE-20260210-5894', NULL, 1, 5500.00, 6000.00, 'No', 'CASH', '', NULL, '2026-02-10 14:26:21', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(24, 'SALE-20260210-3899', NULL, 1, 5500.00, 6000.00, 'No', 'CASH', '', NULL, '2026-02-10 14:26:39', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(25, 'SALE-20260210-3459', NULL, 1, 7300.00, 7500.00, 'No', 'CASH', '', NULL, '2026-02-10 14:32:27', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(26, 'SALE-20260210-5782', NULL, 1, 7300.00, 7500.00, 'No', 'CASH', '', NULL, '2026-02-10 14:36:38', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(27, 'SALE-20260210-8798', NULL, 1, 1800.00, 2000.00, 'No', 'CASH', '', NULL, '2026-02-10 14:37:05', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(28, 'SALE-20260210-4248', NULL, 1, 5500.00, 6000.00, 'No', 'CASH', '', NULL, '2026-02-10 14:45:02', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(29, 'SALE-20260210-6629', NULL, 1, 11000.00, 11000.00, 'No', 'CASH', '', NULL, '2026-02-10 14:52:33', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(30, 'SALE-20260210-7099', NULL, 1, 16500.00, 20000.00, 'No', 'CASH', '', NULL, '2026-02-10 14:56:58', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(31, 'SALE-20260210-2979', NULL, 1, 1800.00, 2000.00, 'No', 'CASH', '', NULL, '2026-02-10 15:34:31', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(32, 'SALE-20260210-6126', NULL, 1, 5500.00, 5500.00, 'No', 'CASH', '', NULL, '2026-02-10 15:41:19', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 0.00),
(33, 'INV-20260322-0001', NULL, 1, 1800.00, 1800.00, 'No', 'CASH', '', NULL, '2026-03-22 04:31:43', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 1800.00),
(34, 'INV-20260322-0002', NULL, 1, 1800.00, 1800.00, 'No', 'CASH', '', NULL, '2026-03-22 05:32:44', 'COMPLETED', 10.00, 'PERCENT', 180.00, 0.00, 1620.00),
(35, 'INV-20260322-0003', NULL, 1, 1800.00, 2000.00, 'No', 'CASH', '', NULL, '2026-03-22 05:49:08', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 1800.00),
(36, 'INV-20260322-0004', NULL, 1, 1800.00, 2000.00, 'No', 'CASH', '', NULL, '2026-03-22 05:52:30', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 1800.00),
(37, 'INV-20260322-0005', NULL, 1, 5500.00, 6000.00, 'No', 'CASH', '', NULL, '2026-03-22 05:52:56', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 5500.00),
(38, 'INV-20260322-0006', NULL, 1, 5500.00, 5500.00, 'No', 'CASH', '', NULL, '2026-03-22 06:03:53', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 5500.00),
(39, 'INV-20260322-0007', NULL, 1, 5500.00, 6000.00, 'No', 'CASH', '', NULL, '2026-03-22 06:15:08', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 5500.00),
(40, 'INV-20260322-0008', NULL, 1, 5500.00, 6000.00, 'No', 'CASH', '', NULL, '2026-03-22 06:15:52', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 5500.00),
(41, 'INV-20260322-0009', NULL, 1, 5500.00, 6000.00, 'No', 'CASH', '', NULL, '2026-03-22 06:47:45', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 5500.00),
(42, 'INV-20260322-0010', NULL, 1, 5500.00, 6000.00, 'No', 'CASH', '', NULL, '2026-03-22 06:48:52', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 5500.00),
(43, 'INV-20260322-0011', NULL, 1, 5500.00, 4950.00, 'No', 'GCASH', '71327912-481264242', NULL, '2026-03-22 14:07:21', 'COMPLETED', 10.00, 'PERCENT', 550.00, 0.00, 4950.00),
(46, 'INV-20260322-0012', NULL, 1, 0.00, 19000.00, 'No', 'CASH', '', NULL, '2026-03-22 15:39:00', 'COMPLETED', 0.00, 'FIXED', 0.00, 0.00, 18300.00);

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
  `Exchange_Date` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `sales_item`
--

INSERT INTO `sales_item` (`Item_ID`, `Sale_ID`, `Variant_ID`, `Quantity`, `Price`, `Status`, `Exchange_Date`) VALUES
(7, 10, 2, 1, 5500.00, 'SOLD', NULL),
(8, 11, 3, 1, 5500.00, 'SOLD', NULL),
(9, 11, 1, 1, 5500.00, 'SOLD', NULL),
(10, 12, 5, 1, 1800.00, 'SOLD', NULL),
(11, 13, 2, 1, 5500.00, 'SOLD', NULL),
(12, 14, 5, 1, 1800.00, 'SOLD', NULL),
(13, 15, 5, 1, 1800.00, 'SOLD', NULL),
(14, 16, 5, 1, 1800.00, 'SOLD', NULL),
(15, 17, 1, 1, 5500.00, 'SOLD', NULL),
(16, 18, 1, 1, 5500.00, 'SOLD', NULL),
(17, 19, 1, 1, 5500.00, 'SOLD', NULL),
(18, 20, 1, 1, 5500.00, 'SOLD', NULL),
(19, 21, 1, 1, 5500.00, 'SOLD', NULL),
(20, 22, 4, 1, 5500.00, 'SOLD', NULL),
(21, 23, 4, 1, 5500.00, 'SOLD', NULL),
(22, 24, 4, 1, 5500.00, 'SOLD', NULL),
(23, 25, 4, 1, 5500.00, 'SOLD', NULL),
(24, 25, 5, 1, 1800.00, 'SOLD', NULL),
(25, 26, 4, 1, 5500.00, 'SOLD', NULL),
(26, 26, 5, 1, 1800.00, 'SOLD', NULL),
(27, 27, 5, 1, 1800.00, 'SOLD', NULL),
(28, 28, 4, 1, 5500.00, 'SOLD', NULL),
(29, 29, 4, 1, 5500.00, 'SOLD', NULL),
(30, 29, 1, 1, 5500.00, 'SOLD', NULL),
(31, 30, 4, 3, 5500.00, 'SOLD', NULL),
(32, 31, 5, 1, 1800.00, 'SOLD', NULL),
(33, 32, 2, 1, 5500.00, 'SOLD', NULL),
(34, 33, 5, 1, 1800.00, 'SOLD', NULL),
(35, 34, 5, 1, 1800.00, 'SOLD', NULL),
(36, 35, 5, 1, 1800.00, 'SOLD', NULL),
(37, 36, 5, 1, 1800.00, 'SOLD', NULL),
(38, 37, 2, 1, 5500.00, 'SOLD', NULL),
(39, 38, 2, 1, 5500.00, 'SOLD', NULL),
(40, 39, 2, 1, 5500.00, 'SOLD', NULL),
(41, 40, 4, 1, 5500.00, 'SOLD', NULL),
(42, 41, 4, 1, 5500.00, 'SOLD', NULL),
(43, 42, 4, 1, 5500.00, 'SOLD', NULL),
(44, 43, 1, 1, 5500.00, 'SOLD', NULL),
(47, 46, 5, 1, 1800.00, 'SOLD', NULL),
(48, 46, 4, 1, 5500.00, 'SOLD', NULL),
(49, 46, 3, 2, 5500.00, 'SOLD', NULL);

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
  `receipt_header` text DEFAULT 'Premium Sneakers & Streetwear',
  `receipt_footer` text DEFAULT 'NO REFUND • NO EXCHANGE\nThank you for shopping!'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `settings`
--

INSERT INTO `settings` (`id`, `store_name`, `store_address`, `store_contact`, `theme`, `receipt_header`, `receipt_footer`) VALUES
(1, 'KICKS ON THE SOUTH', ' phase3 block16 lot34, southville 3, Poblacion, Muntinlupa, 1776 Metro Manila', '0929 976 4160', 'dark', 'Premium Sneakers & Streetwear', 'Thank you for shopping!');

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
(4, '10', 'US'),
(5, '11', 'US'),
(1, '7', 'US'),
(2, '8', 'US'),
(3, '9', 'US');

-- --------------------------------------------------------

--
-- Table structure for table `stock_audit`
--

CREATE TABLE `stock_audit` (
  `audit_id` int(11) NOT NULL,
  `audit_date` date NOT NULL,
  `audit_type` enum('START_OF_DAY','END_OF_DAY') NOT NULL,
  `recorded_by` int(11) DEFAULT NULL,
  `updated_by` int(11) DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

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
-- Table structure for table `supplier`
--

CREATE TABLE `supplier` (
  `Supplier_ID` int(11) NOT NULL,
  `Supplier_Name` varchar(50) NOT NULL,
  `Contact_Number` varchar(15) DEFAULT NULL,
  `Email` varchar(255) DEFAULT NULL,
  `Address` text DEFAULT NULL,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `supplier`
--

INSERT INTO `supplier` (`Supplier_ID`, `Supplier_Name`, `Contact_Number`, `Email`, `Address`, `Created_At`) VALUES
(1, 'Shoe Factory', '0987654321', 'factory@gmail.com', 'Las Pinas City', '2026-02-09 14:43:48');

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

-- --------------------------------------------------------

--
-- Table structure for table `transaction`
--

CREATE TABLE `transaction` (
  `Transaction_ID` int(11) NOT NULL,
  `Transaction_Type` enum('PURCHASE','SALE','EXCHANGE','RETURN_SUPPLIER') NOT NULL,
  `Transaction_Number` varchar(50) NOT NULL,
  `is_Online` enum('Yes','No') NOT NULL DEFAULT 'No',
  `Transaction_Date` timestamp NOT NULL DEFAULT current_timestamp(),
  `Processed_By` int(11) NOT NULL,
  `Approved_By` int(11) DEFAULT NULL,
  `Reference_ID` int(11) DEFAULT NULL,
  `Customer_ID` int(11) DEFAULT NULL,
  `Supplier_ID` int(11) DEFAULT NULL,
  `Status` enum('PENDING','COMPLETED','CANCELLED') DEFAULT 'PENDING',
  `Notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `transaction`
--

INSERT INTO `transaction` (`Transaction_ID`, `Transaction_Type`, `Transaction_Number`, `is_Online`, `Transaction_Date`, `Processed_By`, `Approved_By`, `Reference_ID`, `Customer_ID`, `Supplier_ID`, `Status`, `Notes`) VALUES
(6, 'SALE', 'SALE-20260201-6120', '', '2026-02-01 15:50:26', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(7, 'SALE', 'SALE-20260201-1404', '', '2026-02-01 15:51:56', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(8, 'SALE', 'SALE-20260201-5958', '', '2026-02-01 16:10:23', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(9, 'SALE', 'SALE-20260201-6979', 'Yes', '2026-02-01 16:34:36', 1, NULL, 0, 1, NULL, 'COMPLETED', NULL),
(10, 'PURCHASE', 'TRANS-PO-20260209-4867', 'No', '2026-02-09 14:57:46', 1, 1, 1, NULL, 1, 'COMPLETED', 'PO Request: PO-20260209-2841'),
(11, 'PURCHASE', 'TRANS-PO-20260209-2251', 'No', '2026-02-09 15:01:38', 1, 1, 2, NULL, 1, 'COMPLETED', 'PO Request: PO-20260209-6497'),
(12, 'PURCHASE', 'RECEIVE-20260209-6785', 'No', '2026-02-09 15:20:35', 1, NULL, 1, NULL, 1, 'COMPLETED', 'Received 1 units for PO: PO-20260209-2841'),
(13, 'PURCHASE', 'RECEIVE-20260209-4339', 'No', '2026-02-09 15:32:35', 1, NULL, 1, NULL, 1, 'COMPLETED', 'Received 1 units for PO: PO-20260209-2841'),
(14, 'SALE', 'SALE-20260210-3203', 'No', '2026-02-10 13:42:16', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(15, 'SALE', 'SALE-20260210-7663', 'No', '2026-02-10 13:58:12', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(16, 'SALE', 'SALE-20260210-5253', 'No', '2026-02-10 14:04:30', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(17, 'SALE', 'SALE-20260210-9812', 'No', '2026-02-10 14:04:58', 1, NULL, 2147483647, NULL, NULL, 'COMPLETED', NULL),
(18, 'SALE', 'SALE-20260210-3787', 'No', '2026-02-10 14:11:38', 1, NULL, 2147483647, NULL, NULL, 'COMPLETED', NULL),
(19, 'SALE', 'SALE-20260210-4869', 'No', '2026-02-10 14:12:02', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(20, 'SALE', 'SALE-20260210-9943', 'No', '2026-02-10 14:18:30', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(21, 'SALE', 'SALE-20260210-5118', 'No', '2026-02-10 14:23:34', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(22, 'SALE', 'SALE-20260210-4870', 'No', '2026-02-10 14:24:16', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(23, 'SALE', 'SALE-20260210-5894', 'No', '2026-02-10 14:26:21', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(24, 'SALE', 'SALE-20260210-3899', 'No', '2026-02-10 14:26:39', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(25, 'SALE', 'SALE-20260210-3459', 'No', '2026-02-10 14:32:27', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(26, 'SALE', 'SALE-20260210-5782', 'No', '2026-02-10 14:36:38', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(27, 'SALE', 'SALE-20260210-8798', 'No', '2026-02-10 14:37:05', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(28, 'SALE', 'SALE-20260210-4248', 'No', '2026-02-10 14:45:02', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(29, 'SALE', 'SALE-20260210-6629', 'No', '2026-02-10 14:52:33', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(30, 'SALE', 'SALE-20260210-7099', 'No', '2026-02-10 14:56:58', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(31, 'PURCHASE', 'TRANS-PO-20260210-8039', 'No', '2026-02-10 15:28:30', 5, NULL, 3, NULL, 1, 'PENDING', 'PO Request: PO-20260210-7213'),
(32, 'PURCHASE', 'RECEIVE-20260210-4956', 'No', '2026-02-10 15:30:53', 1, NULL, 2, NULL, 1, 'COMPLETED', 'Received 10 units for PO: PO-20260209-6497'),
(33, 'PURCHASE', 'TRANS-PO-20260210-6159', 'No', '2026-02-10 15:33:29', 1, NULL, 4, NULL, 1, 'PENDING', 'PO Request: PO-20260210-3320'),
(34, 'SALE', 'SALE-20260210-2979', 'No', '2026-02-10 15:34:31', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(35, 'SALE', 'SALE-20260210-6126', 'No', '2026-02-10 15:41:19', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(36, 'SALE', 'INV-20260322-0001', 'No', '2026-03-22 04:31:43', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(37, 'SALE', 'INV-20260322-0002', 'No', '2026-03-22 05:32:44', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(38, 'SALE', 'INV-20260322-0003', 'No', '2026-03-22 05:49:08', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(39, 'SALE', 'INV-20260322-0004', 'No', '2026-03-22 05:52:30', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(40, 'SALE', 'INV-20260322-0005', 'No', '2026-03-22 05:52:56', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(41, 'SALE', 'INV-20260322-0006', 'No', '2026-03-22 06:03:53', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(42, 'SALE', 'INV-20260322-0007', 'No', '2026-03-22 06:15:08', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(43, 'SALE', 'INV-20260322-0008', 'No', '2026-03-22 06:15:52', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(44, 'SALE', 'INV-20260322-0009', 'No', '2026-03-22 06:47:45', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(45, 'SALE', 'INV-20260322-0010', 'No', '2026-03-22 06:48:52', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL),
(46, 'SALE', 'INV-20260322-0011', 'No', '2026-03-22 14:07:21', 1, NULL, 71327912, NULL, NULL, 'COMPLETED', NULL),
(49, 'SALE', 'INV-20260322-0012', 'No', '2026-03-22 15:39:00', 1, NULL, 0, NULL, NULL, 'COMPLETED', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `transaction_details`
--

CREATE TABLE `transaction_details` (
  `Detail_ID` int(11) NOT NULL,
  `Transaction_ID` int(11) NOT NULL,
  `Variant_ID` int(11) NOT NULL,
  `Quantity` int(11) NOT NULL,
  `Previous_Stock` int(11) NOT NULL,
  `New_Stock` int(11) NOT NULL,
  `Unit_Price` decimal(10,2) NOT NULL,
  `Subtotal` decimal(12,2) GENERATED ALWAYS AS (abs(`Quantity`) * `Unit_Price`) STORED
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `transaction_details`
--

INSERT INTO `transaction_details` (`Detail_ID`, `Transaction_ID`, `Variant_ID`, `Quantity`, `Previous_Stock`, `New_Stock`, `Unit_Price`) VALUES
(6, 6, 2, 1, 19, 18, 5500.00),
(7, 7, 3, 1, 20, 19, 5500.00),
(8, 7, 1, 1, 20, 19, 5500.00),
(9, 8, 5, 1, 10, 9, 1800.00),
(10, 9, 2, 1, 18, 17, 5500.00),
(11, 12, 5, 1, 9, 10, 1200.00),
(12, 13, 5, 1, 10, 11, 1200.00),
(13, 14, 5, 1, 11, 10, 1800.00),
(14, 15, 5, 1, 10, 9, 1800.00),
(15, 16, 5, 1, 9, 8, 1800.00),
(16, 17, 1, 1, 19, 18, 5500.00),
(17, 18, 1, 1, 18, 17, 5500.00),
(18, 19, 1, 1, 17, 16, 5500.00),
(19, 20, 1, 1, 16, 15, 5500.00),
(20, 21, 1, 1, 15, 14, 5500.00),
(21, 22, 4, 1, 20, 19, 5500.00),
(22, 23, 4, 1, 19, 18, 5500.00),
(23, 24, 4, 1, 18, 17, 5500.00),
(24, 25, 4, 1, 17, 16, 5500.00),
(25, 25, 5, 1, 8, 7, 1800.00),
(26, 26, 4, 1, 16, 15, 5500.00),
(27, 26, 5, 1, 7, 6, 1800.00),
(28, 27, 5, 1, 6, 5, 1800.00),
(29, 28, 4, 1, 15, 14, 5500.00),
(30, 29, 4, 1, 14, 13, 5500.00),
(31, 29, 1, 1, 14, 13, 5500.00),
(32, 30, 4, 3, 13, 10, 5500.00),
(33, 32, 2, 10, 2, 12, 4200.00),
(34, 34, 5, 1, 5, 4, 1800.00),
(35, 35, 2, 1, 12, 11, 5500.00),
(36, 36, 5, 1, 4, 3, 1800.00),
(37, 37, 5, 1, 3, 2, 1800.00),
(38, 38, 5, 1, 2, 1, 1800.00),
(39, 39, 5, 1, 1, 0, 1800.00),
(40, 40, 2, 1, 11, 10, 5500.00),
(41, 41, 2, 1, 10, 9, 5500.00),
(42, 42, 2, 1, 9, 8, 5500.00),
(43, 43, 4, 1, 10, 9, 5500.00),
(44, 44, 4, 1, 9, 8, 5500.00),
(45, 45, 4, 1, 8, 7, 5500.00),
(46, 46, 1, 1, 13, 12, 5500.00),
(49, 49, 5, 1, 10, 9, 1800.00),
(50, 49, 4, 1, 7, 6, 5500.00),
(51, 49, 3, 2, 19, 17, 5500.00);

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
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`User_ID`, `Username`, `First_Name`, `Last_Name`, `Email`, `Password_Hash`, `Role`, `Status`, `Last_Login`, `Changed_Password`, `Login_Attempts`, `Created_At`) VALUES
(1, 'admin', 'James', 'Reid', 'loa.bsitoutreach.s0014@gmail.com', '$2y$10$BFX/5wJT51FRNQhvbN5pEuzGjIM9NsQGHKiK3tYJDD.Yi.9yYchIy', 'ADMIN', 'ACTIVE', '2026-03-22 23:25:44', 0, 3, '2026-01-27 11:50:17'),
(5, 'staff1', 'John', 'Doe', '10cineeeee@gmail.com', '$2y$10$AVlKenX3TpcB.MqLVPjCROKI.rgPuLb2TI/tbPMK7fJNZAAcZnI/6', 'INVENTORY_STAFF', 'ACTIVE', '2026-03-17 22:18:45', 0, 1, '2026-02-10 15:13:14'),
(6, 'France', 'Francine', 'Obis', 'loa.bsitoutreach.s0015@gmail.com', '$2y$10$GoiErggN2PYVw1tmdycRDuKIlT9BymjWifmQyt1UdaTnlCO3jrDNO', 'INVENTORY_STAFF', 'ACTIVE', '2026-03-18 01:04:32', 0, 3, '2026-03-17 16:59:16');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `cart_action_logs`
--
ALTER TABLE `cart_action_logs`
  ADD PRIMARY KEY (`log_id`);

--
-- Indexes for table `cash_drawer`
--
ALTER TABLE `cash_drawer`
  ADD PRIMARY KEY (`Drawer_ID`),
  ADD KEY `User_ID` (`User_ID`);

--
-- Indexes for table `category`
--
ALTER TABLE `category`
  ADD PRIMARY KEY (`Category_ID`),
  ADD UNIQUE KEY `Category_Name` (`Category_Name`);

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
  ADD PRIMARY KEY (`Customer_ID`);

--
-- Indexes for table `inventory`
--
ALTER TABLE `inventory`
  ADD PRIMARY KEY (`Inventory_ID`),
  ADD UNIQUE KEY `Variant_ID` (`Variant_ID`);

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
-- Indexes for table `product_variants`
--
ALTER TABLE `product_variants`
  ADD PRIMARY KEY (`Variant_ID`),
  ADD UNIQUE KEY `SKU` (`SKU`),
  ADD UNIQUE KEY `unique_variant` (`Product_ID`,`Size_ID`,`Color_ID`),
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
  ADD PRIMARY KEY (`Promo_ID`,`Product_ID`),
  ADD KEY `Product_ID` (`Product_ID`);

--
-- Indexes for table `purchase_orders`
--
ALTER TABLE `purchase_orders`
  ADD PRIMARY KEY (`Purchase_Order_ID`),
  ADD UNIQUE KEY `PO_Number` (`PO_Number`),
  ADD KEY `Supplier_ID` (`Supplier_ID`),
  ADD KEY `User_ID` (`User_ID`);

--
-- Indexes for table `rtv_records`
--
ALTER TABLE `rtv_records`
  ADD PRIMARY KEY (`rtv_id`),
  ADD KEY `Variant_ID` (`Variant_ID`),
  ADD KEY `Supplier_ID` (`Supplier_ID`);

--
-- Indexes for table `sales`
--
ALTER TABLE `sales`
  ADD PRIMARY KEY (`Sale_ID`),
  ADD UNIQUE KEY `Sale_Number` (`Sale_Number`),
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
-- Indexes for table `stock_audit`
--
ALTER TABLE `stock_audit`
  ADD PRIMARY KEY (`audit_id`);

--
-- Indexes for table `stock_audit_details`
--
ALTER TABLE `stock_audit_details`
  ADD PRIMARY KEY (`audit_detail_id`);

--
-- Indexes for table `supplier`
--
ALTER TABLE `supplier`
  ADD PRIMARY KEY (`Supplier_ID`);

--
-- Indexes for table `system_audit_logs`
--
ALTER TABLE `system_audit_logs`
  ADD PRIMARY KEY (`Log_ID`),
  ADD KEY `User_ID` (`User_ID`);

--
-- Indexes for table `transaction`
--
ALTER TABLE `transaction`
  ADD PRIMARY KEY (`Transaction_ID`),
  ADD UNIQUE KEY `Transaction_Number` (`Transaction_Number`),
  ADD KEY `Processed_By` (`Processed_By`),
  ADD KEY `Approved_By` (`Approved_By`),
  ADD KEY `Customer_ID` (`Customer_ID`),
  ADD KEY `Supplier_ID` (`Supplier_ID`);

--
-- Indexes for table `transaction_details`
--
ALTER TABLE `transaction_details`
  ADD PRIMARY KEY (`Detail_ID`),
  ADD KEY `Transaction_ID` (`Transaction_ID`),
  ADD KEY `Variant_ID` (`Variant_ID`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`User_ID`),
  ADD UNIQUE KEY `Username` (`Username`),
  ADD UNIQUE KEY `idx_user_email` (`Email`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `cart_action_logs`
--
ALTER TABLE `cart_action_logs`
  MODIFY `log_id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=11;

--
-- AUTO_INCREMENT for table `cash_drawer`
--
ALTER TABLE `cash_drawer`
  MODIFY `Drawer_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `category`
--
ALTER TABLE `category`
  MODIFY `Category_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `colors`
--
ALTER TABLE `colors`
  MODIFY `Color_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `customer`
--
ALTER TABLE `customer`
  MODIFY `Customer_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `inventory`
--
ALTER TABLE `inventory`
  MODIFY `Inventory_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=11;

--
-- AUTO_INCREMENT for table `products`
--
ALTER TABLE `products`
  MODIFY `Product_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=17;

--
-- AUTO_INCREMENT for table `product_variants`
--
ALTER TABLE `product_variants`
  MODIFY `Variant_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `promotions`
--
ALTER TABLE `promotions`
  MODIFY `Promo_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `purchase_orders`
--
ALTER TABLE `purchase_orders`
  MODIFY `Purchase_Order_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `rtv_records`
--
ALTER TABLE `rtv_records`
  MODIFY `rtv_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `sales`
--
ALTER TABLE `sales`
  MODIFY `Sale_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=47;

--
-- AUTO_INCREMENT for table `sales_item`
--
ALTER TABLE `sales_item`
  MODIFY `Item_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=50;

--
-- AUTO_INCREMENT for table `settings`
--
ALTER TABLE `settings`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `sizes`
--
ALTER TABLE `sizes`
  MODIFY `Size_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `stock_audit`
--
ALTER TABLE `stock_audit`
  MODIFY `audit_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `stock_audit_details`
--
ALTER TABLE `stock_audit_details`
  MODIFY `audit_detail_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `supplier`
--
ALTER TABLE `supplier`
  MODIFY `Supplier_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `system_audit_logs`
--
ALTER TABLE `system_audit_logs`
  MODIFY `Log_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `transaction`
--
ALTER TABLE `transaction`
  MODIFY `Transaction_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=50;

--
-- AUTO_INCREMENT for table `transaction_details`
--
ALTER TABLE `transaction_details`
  MODIFY `Detail_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=52;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `User_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `cash_drawer`
--
ALTER TABLE `cash_drawer`
  ADD CONSTRAINT `cash_drawer_ibfk_1` FOREIGN KEY (`User_ID`) REFERENCES `users` (`User_ID`);

--
-- Constraints for table `inventory`
--
ALTER TABLE `inventory`
  ADD CONSTRAINT `inventory_ibfk_1` FOREIGN KEY (`Variant_ID`) REFERENCES `product_variants` (`Variant_ID`);

--
-- Constraints for table `pos_cart_sessions`
--
ALTER TABLE `pos_cart_sessions`
  ADD CONSTRAINT `pos_cart_sessions_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`User_ID`) ON DELETE CASCADE;

--
-- Constraints for table `products`
--
ALTER TABLE `products`
  ADD CONSTRAINT `products_ibfk_1` FOREIGN KEY (`Category_ID`) REFERENCES `category` (`Category_ID`);

--
-- Constraints for table `product_variants`
--
ALTER TABLE `product_variants`
  ADD CONSTRAINT `product_variants_ibfk_1` FOREIGN KEY (`Product_ID`) REFERENCES `products` (`Product_ID`),
  ADD CONSTRAINT `product_variants_ibfk_2` FOREIGN KEY (`Size_ID`) REFERENCES `sizes` (`Size_ID`),
  ADD CONSTRAINT `product_variants_ibfk_3` FOREIGN KEY (`Color_ID`) REFERENCES `colors` (`Color_ID`);

--
-- Constraints for table `promotion_products`
--
ALTER TABLE `promotion_products`
  ADD CONSTRAINT `promotion_products_ibfk_1` FOREIGN KEY (`Promo_ID`) REFERENCES `promotions` (`Promo_ID`) ON DELETE CASCADE,
  ADD CONSTRAINT `promotion_products_ibfk_2` FOREIGN KEY (`Product_ID`) REFERENCES `products` (`Product_ID`) ON DELETE CASCADE;

--
-- Constraints for table `purchase_orders`
--
ALTER TABLE `purchase_orders`
  ADD CONSTRAINT `purchase_orders_ibfk_1` FOREIGN KEY (`Supplier_ID`) REFERENCES `supplier` (`Supplier_ID`),
  ADD CONSTRAINT `purchase_orders_ibfk_2` FOREIGN KEY (`User_ID`) REFERENCES `users` (`User_ID`);

--
-- Constraints for table `rtv_records`
--
ALTER TABLE `rtv_records`
  ADD CONSTRAINT `rtv_records_ibfk_1` FOREIGN KEY (`Variant_ID`) REFERENCES `product_variants` (`Variant_ID`),
  ADD CONSTRAINT `rtv_records_ibfk_2` FOREIGN KEY (`Supplier_ID`) REFERENCES `supplier` (`Supplier_ID`);

--
-- Constraints for table `sales`
--
ALTER TABLE `sales`
  ADD CONSTRAINT `sales_ibfk_1` FOREIGN KEY (`Customer_ID`) REFERENCES `customer` (`Customer_ID`),
  ADD CONSTRAINT `sales_ibfk_2` FOREIGN KEY (`User_ID`) REFERENCES `users` (`User_ID`);

--
-- Constraints for table `sales_item`
--
ALTER TABLE `sales_item`
  ADD CONSTRAINT `sales_item_ibfk_1` FOREIGN KEY (`Sale_ID`) REFERENCES `sales` (`Sale_ID`),
  ADD CONSTRAINT `sales_item_ibfk_2` FOREIGN KEY (`Variant_ID`) REFERENCES `product_variants` (`Variant_ID`);

--
-- Constraints for table `system_audit_logs`
--
ALTER TABLE `system_audit_logs`
  ADD CONSTRAINT `audit_logs_ibfk_1` FOREIGN KEY (`User_ID`) REFERENCES `users` (`User_ID`);

--
-- Constraints for table `transaction`
--
ALTER TABLE `transaction`
  ADD CONSTRAINT `transaction_ibfk_1` FOREIGN KEY (`Processed_By`) REFERENCES `users` (`User_ID`),
  ADD CONSTRAINT `transaction_ibfk_2` FOREIGN KEY (`Approved_By`) REFERENCES `users` (`User_ID`),
  ADD CONSTRAINT `transaction_ibfk_3` FOREIGN KEY (`Customer_ID`) REFERENCES `customer` (`Customer_ID`),
  ADD CONSTRAINT `transaction_ibfk_4` FOREIGN KEY (`Supplier_ID`) REFERENCES `supplier` (`Supplier_ID`);

--
-- Constraints for table `transaction_details`
--
ALTER TABLE `transaction_details`
  ADD CONSTRAINT `transaction_details_ibfk_1` FOREIGN KEY (`Transaction_ID`) REFERENCES `transaction` (`Transaction_ID`),
  ADD CONSTRAINT `transaction_details_ibfk_2` FOREIGN KEY (`Variant_ID`) REFERENCES `product_variants` (`Variant_ID`);
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
