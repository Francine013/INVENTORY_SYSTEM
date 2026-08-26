$f = 'c:\xampp\htdocs\INVENTORY_SYSTEM\reports.php'
$c = [System.IO.File]::ReadAllText($f, [System.Text.Encoding]::UTF8)

# The logic block to replace:
$oldBlock = @"
                default:
                    // 'all'
                    `$finalSql = "{`$transactionSql} UNION ALL {`$cartSql} ORDER BY COALESCE(Reference_Number, Entry_ID), CASE WHEN COALESCE(Category_Name, 'N/A') = 'Sock-Freebies' THEN 1 ELSE 0 END, Entry_Date DESC";
                    break;
            }

            `$stmt = `$conn->prepare(`$finalSql);
            if (`$is_date_filter) {
                if (`$activity_filter === 'void_items' || `$activity_filter === 'all') {
                    `$stmt->bindValue(':cart_date_from', `$date_from . ' 00:00:00');
                    `$stmt->bindValue(':cart_date_to', `$date_to . ' 23:59:59');
                }
                if (`$activity_filter !== 'void_items') {
                    `$stmt->bindValue(':date_from', `$date_from . ' 00:00:00');
                    `$stmt->bindValue(':date_to', `$date_to . ' 23:59:59');
                }
            }
            `$stmt->execute();
            `$allData = `$stmt->fetchAll(PDO::FETCH_ASSOC);
            `$totalRecords = count(`$allData);
            `$totalPages = `$render_full_table ? 1 : ceil(`$totalRecords / `$limit);
            `$reportData = `$render_full_table ? `$allData : array_slice(`$allData, `$offset, `$limit);
"@

$newBlock = @"
                default:
                    // 'all' - handled below separately to group datasets by section
                    `$finalSql = ""; 
                    break;
            }

            `$reportData = [];
            `$totalRecords = 0;
            `$totalPages = 1;

            if ((`$activity_filter ?? 'all') === 'all') {
                `$sectionQueries = [
                    'Purchase Order Logs' => `$transactionSql . " AND t.Activity_Type = 'PURCHASE_ORDER' ORDER BY Entry_Date DESC",
                    'Sales Transaction Logs' => `$transactionSql . " AND t.Activity_Type = 'SALE' ORDER BY Entry_Date DESC",
                    'Damaged Product Logs' => `$transactionSql . " AND t.Activity_Type = 'ADJUSTMENT' AND t.Notes LIKE '%[DAMAGED PRODUCT]%' ORDER BY Entry_Date DESC",
                    'Returned' => `$transactionSql . " AND t.Activity_Type = 'RETURNED' ORDER BY Entry_Date DESC",
                    'Exchange' => `$transactionSql . " AND t.Activity_Type = 'EXCHANGE' AND COALESCE(cat.Category_Name, 'N/A') != 'Sock-Freebies' ORDER BY Entry_Date DESC",
                    'Return to Vendor (RTV)' => `$rtvSql . " ORDER BY Entry_Date DESC",
                    'Void & Cancelled Transactions' => `$transactionSql . " AND (t.Activity_Type = 'VOID' OR t.Status IN ('CANCELLED', 'Cancelled')) ORDER BY Entry_Date DESC",
                    'Cart Logs' => `$cartSql . " ORDER BY Entry_Date DESC"
                ];
                
                `$allSectionData = [];
                foreach (`$sectionQueries as `$label => `$sql) {
                    `$stmt = `$conn->prepare(`$sql);
                    if (`$is_date_filter) {
                        `$dateStart = `$date_from . ' 00:00:00';
                        `$dateEnd = `$date_to . ' 23:59:59';
                        if (`$label === 'Cart Logs') {
                            `$stmt->bindValue(':cart_date_from', `$dateStart);
                            `$stmt->bindValue(':cart_date_to', `$dateEnd);
                        } elseif (`$label === 'Return to Vendor (RTV)') {
                            `$stmt->bindValue(':date_from', `$dateStart);
                            `$stmt->bindValue(':date_to', `$dateEnd);
                        } else {
                            `$stmt->bindValue(':date_from', `$dateStart);
                            `$stmt->bindValue(':date_to', `$dateEnd);
                        }
                    }
                    `$stmt->execute();
                    `$secData = `$stmt->fetchAll(PDO::FETCH_ASSOC);
                    if (!empty(`$secData)) {
                        `$allSectionData[`$label] = `$secData;
                        `$totalRecords += count(`$secData);
                    }
                }
                // Because there are multiple groups, pagination is disabled in 'all' view to keep grouping coherent.
                `$reportData = `$allSectionData;
            } else {
                `$stmt = `$conn->prepare(`$finalSql);
                if (`$is_date_filter) {
                    if (`$activity_filter === 'void_items') {
                        `$stmt->bindValue(':cart_date_from', `$date_from . ' 00:00:00');
                        `$stmt->bindValue(':cart_date_to', `$date_to . ' 23:59:59');
                    } else {
                        `$stmt->bindValue(':date_from', `$date_from . ' 00:00:00');
                        `$stmt->bindValue(':date_to', `$date_to . ' 23:59:59');
                    }
                }
                `$stmt->execute();
                `$allData = `$stmt->fetchAll(PDO::FETCH_ASSOC);
                `$totalRecords = count(`$allData);
                `$totalPages = `$render_full_table ? 1 : ceil(`$totalRecords / `$limit);
                `$reportData = `$render_full_table ? `$allData : array_slice(`$allData, `$offset, `$limit);
            }
"@

if ($c.Contains($oldBlock)) {
    $c = $c.Replace($oldBlock, $newBlock)
    [System.IO.File]::WriteAllText($f, $c, [System.Text.Encoding]::UTF8)
    Write-Host "Replaced successfully."
}
else {
    Write-Host "Target block not found."
    # Output part of the file to see why it didnt match
    $c.Substring($c.IndexOf("default:"), 1000)
}
