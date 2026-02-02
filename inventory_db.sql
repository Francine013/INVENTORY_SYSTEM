-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Feb 01, 2026 at 03:02 PM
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
(1, 1, 20, '2026-02-01 13:57:06'),
(2, 2, 20, '2026-02-01 13:57:06'),
(3, 3, 20, '2026-02-01 13:57:30'),
(4, 4, 20, '2026-02-01 13:57:30');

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
  `Status` enum('ACTIVE','INACTIVE','DISCONTINUED') DEFAULT 'ACTIVE',
  `Date_Added` timestamp NOT NULL DEFAULT current_timestamp(),
  `Updated_At` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `products`
--

INSERT INTO `products` (`Product_ID`, `Brand`, `Category_ID`, `Product_Name`, `Code_Name`, `Cost_Price`, `Selling_Price`, `Status`, `Date_Added`, `Updated_At`) VALUES
(1, 'Nike', 1, 'Nike Air Force 1 Low', 'NK-AF1-L', 4200.00, 5500.00, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(2, 'Adidas', 1, 'Adidas Ultraboost 22', 'AD-UB22', 6000.00, 7800.00, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(3, 'Puma', 1, 'Puma RS-X Reinvention', 'PM-RSX', 4800.00, 6200.00, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(4, 'Nike', 2, 'Nike Benassi Slides', 'NK-BEN', 1200.00, 1800.00, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(5, 'Adidas', 2, 'Adidas Adilette Comfort', 'AD-ADI', 1300.00, 1900.00, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(6, 'Puma', 2, 'Puma Popcat Slides', 'PM-POP', 1100.00, 1700.00, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(7, 'Nike', 3, 'Nike Brasilia Training Bag', 'NK-BRS', 2200.00, 3200.00, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(8, 'Adidas', 3, 'Adidas Classic Backpack', 'AD-BACK', 2400.00, 3500.00, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(9, 'Puma', 3, 'Puma Phase Backpack', 'PM-PHASE', 2000.00, 3000.00, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(10, 'Nike', 4, 'Nike Dri-FIT Basketball Jersey', 'NK-JRSY', 1500.00, 2300.00, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(11, 'Adidas', 4, 'Adidas Football Jersey', 'AD-JRSY', 1600.00, 2500.00, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(12, 'Puma', 4, 'Puma Training Jersey', 'PM-JRSY', 1400.00, 2200.00, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(13, 'Nike', 5, 'Nike Everyday Crew Socks', 'NK-SOCK', 500.00, 900.00, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(14, 'Adidas', 5, 'Adidas Cushioned Crew Socks', 'AD-SOCK', 550.00, 950.00, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54'),
(15, 'Puma', 5, 'Puma Sports Socks', 'PM-SOCK', 480.00, 850.00, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54');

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
(1, 1, 1, 1, 'SHOES-BLK-9'),
(2, 1, 2, 1, 'SHOES-BLK-10'),
(3, 1, 1, 2, 'SHOES-WHT-9'),
(4, 1, 2, 2, 'SHOES-WHT-10');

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
  `Status` enum('PENDING','RECEIVED','CANCELLED') DEFAULT 'PENDING',
  `Notes` text DEFAULT NULL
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
  `Payment_Method` enum('CASH','GCASH','BANK_TRANSFER','COD','CREDIT_CARD') NOT NULL,
  `Reference_Number` varchar(50) DEFAULT NULL,
  `Sale_Date` timestamp NOT NULL DEFAULT current_timestamp(),
  `Status` enum('COMPLETED','PENDING','CANCELLED','REFUNDED') DEFAULT 'COMPLETED'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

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
  `Status` enum('SOLD','EXCHANGED','RETURNED') DEFAULT 'SOLD',
  `Exchange_Date` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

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

-- --------------------------------------------------------

--
-- Table structure for table `transaction`
--

CREATE TABLE `transaction` (
  `Transaction_ID` int(11) NOT NULL,
  `Transaction_Type` enum('PURCHASE','SALE','EXCHANGE','RETURN_SUPPLIER') NOT NULL,
  `Transaction_Number` varchar(50) NOT NULL,
  `Transaction_Date` timestamp NOT NULL DEFAULT current_timestamp(),
  `Processed_By` int(11) NOT NULL,
  `Approved_By` int(11) DEFAULT NULL,
  `Reference_ID` int(11) DEFAULT NULL,
  `Customer_ID` int(11) DEFAULT NULL,
  `Supplier_ID` int(11) DEFAULT NULL,
  `Status` enum('PENDING','COMPLETED','CANCELLED') DEFAULT 'PENDING',
  `Notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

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

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `User_ID` int(11) NOT NULL,
  `Username` varchar(50) NOT NULL,
  `First_Name` varchar(100) NOT NULL,
  `Last_Name` varchar(100) NOT NULL,
  `Password_Hash` varchar(255) NOT NULL,
  `Role` enum('ADMIN','INVENTORY_STAFF','CASHIER','OWNER') NOT NULL,
  `Status` enum('ACTIVE','INACTIVE') DEFAULT 'ACTIVE',
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`User_ID`, `Username`, `First_Name`, `Last_Name`, `Password_Hash`, `Role`, `Status`, `Created_At`) VALUES
(1, 'admin', 'James', 'Reid', '$2y$10$BbUAT4z.TWzIBWYOdh0YNu5F0m9oBeAo8u0JzTBmWrmgPsszeElf2', 'ADMIN', 'ACTIVE', '2026-01-27 11:50:17');

--
-- Indexes for dumped tables
--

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
-- Indexes for table `purchase_orders`
--
ALTER TABLE `purchase_orders`
  ADD PRIMARY KEY (`Purchase_Order_ID`),
  ADD UNIQUE KEY `PO_Number` (`PO_Number`),
  ADD KEY `Supplier_ID` (`Supplier_ID`),
  ADD KEY `User_ID` (`User_ID`);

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
-- Indexes for table `sizes`
--
ALTER TABLE `sizes`
  ADD PRIMARY KEY (`Size_ID`),
  ADD UNIQUE KEY `unique_size_unit` (`Size`,`Size_Unit`);

--
-- Indexes for table `supplier`
--
ALTER TABLE `supplier`
  ADD PRIMARY KEY (`Supplier_ID`);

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
  ADD UNIQUE KEY `Username` (`Username`);

--
-- AUTO_INCREMENT for dumped tables
--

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
  MODIFY `Customer_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `inventory`
--
ALTER TABLE `inventory`
  MODIFY `Inventory_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `products`
--
ALTER TABLE `products`
  MODIFY `Product_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=16;

--
-- AUTO_INCREMENT for table `product_variants`
--
ALTER TABLE `product_variants`
  MODIFY `Variant_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `purchase_orders`
--
ALTER TABLE `purchase_orders`
  MODIFY `Purchase_Order_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `sales`
--
ALTER TABLE `sales`
  MODIFY `Sale_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `sales_item`
--
ALTER TABLE `sales_item`
  MODIFY `Item_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `sizes`
--
ALTER TABLE `sizes`
  MODIFY `Size_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `supplier`
--
ALTER TABLE `supplier`
  MODIFY `Supplier_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `transaction`
--
ALTER TABLE `transaction`
  MODIFY `Transaction_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `transaction_details`
--
ALTER TABLE `transaction_details`
  MODIFY `Detail_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `User_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `inventory`
--
ALTER TABLE `inventory`
  ADD CONSTRAINT `inventory_ibfk_1` FOREIGN KEY (`Variant_ID`) REFERENCES `product_variants` (`Variant_ID`);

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
-- Constraints for table `purchase_orders`
--
ALTER TABLE `purchase_orders`
  ADD CONSTRAINT `purchase_orders_ibfk_1` FOREIGN KEY (`Supplier_ID`) REFERENCES `supplier` (`Supplier_ID`),
  ADD CONSTRAINT `purchase_orders_ibfk_2` FOREIGN KEY (`User_ID`) REFERENCES `users` (`User_ID`);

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
