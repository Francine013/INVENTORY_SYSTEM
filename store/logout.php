<?php
require_once __DIR__ . '/config.php';
store_no_cache_headers();
// The DB cart is the source of truth; every cart mutation is persisted there
// immediately, so we must NOT write the (possibly stale) session cart back.
session_unset();
session_destroy();
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Logging out...</title>
<script>
    // Replace the current history entry instead of pushing, so the browser
    // Back button cannot return to this page or any authenticated page.
    window.location.replace('login.php');
</script>
<meta http-equiv="refresh" content="0;url=login.php">
</head>
<body>
</body>
</html>
