<?php
/**
 * order.php
 * Directs / aliases orders directly to checkout.php.
 */
$queryString = !empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '';
header('Location: checkout.php' . $queryString);
exit;
