<?php
session_start();
$_SESSION['User_id'] = 1;
$_SESSION['Username'] = 'admin';
$_SESSION['Role'] = 'ADMIN';
$_SESSION['First_Name'] = 'Test';
$_SESSION['Last_Name'] = 'Admin';

$_GET['report_type'] = 'sales_summary';
// no date_from/date_to

ob_start();
include 'c:/xampp/htdocs/INVENTORY_SYSTEM/reports.php';
$html = ob_get_clean();

file_put_contents('c:/xampp/htdocs/INVENTORY_SYSTEM/cli_test_out.html', $html);
echo "HTML written to file";

